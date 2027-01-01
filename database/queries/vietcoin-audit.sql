-- A single PostgreSQL snapshot keeps concurrent settlements and both transfer legs consistent.
WITH defaults AS (
    SELECT cast(:legacy AS bigint) AS starting_balance
), ledger AS (
    SELECT user_id, id, kind, delta, balance_after, event_key, transfer_id,
           lag(balance_after) OVER wallet AS previous_balance,
           lead(id) OVER wallet AS next_id
    FROM accounting_wallet_entries
    WINDOW wallet AS (PARTITION BY user_id ORDER BY id)
), game_entries AS (
    SELECT user_id, game, split_part(event_key, ':', 2) AS match_id,
           -sum(CASE WHEN kind IN ('hold','phom_loss') THEN delta ELSE 0 END) AS held,
           sum(CASE WHEN kind NOT IN ('hold','phom_loss') THEN delta ELSE 0 END) AS returned
    FROM vietcoin_entries
    WHERE kind IN ('hold', 'phom_loss', 'win', 'refund', 'stake_return')
    GROUP BY user_id, game, split_part(event_key, ':', 2)
), expected AS (
    SELECT p.user_id, w.game, w.id::text AS match_id, w.amount AS held,
           CASE WHEN w.status = 'refunded' THEN w.amount
                WHEN w.status <> 'held' AND w.winner_id = p.user_id THEN 2 * w.amount
                ELSE 0 END AS returned
    FROM vietcoin_wagers w
    CROSS JOIN LATERAL (VALUES (w.first_user_id), (w.second_user_id)) p(user_id)
    WHERE p.user_id IS NOT NULL AND w.first_user_id IS NOT NULL AND (w.second_user_id IS NOT NULL OR w.bot_funded)
    UNION ALL
    SELECT user_id, game, match_id::text,
           CASE WHEN game = 'phom' AND reserved = 0 THEN committed ELSE reserved END,
           CASE WHEN game = 'phom' AND reserved = 0 THEN payout
                WHEN status = 'held' THEN 0 ELSE reserved - committed + payout END
    FROM lieng_wagers WHERE user_id IS NOT NULL
), bot_book AS (
    SELECT b.*, f.admin_id, f.bot_id, f.game,
        lag(balance_after,1,0) OVER base AS prior_cash,
        lag(held_after,1,0) OVER base AS prior_held,
        lead(b.id) OVER base AS next_id
    FROM bot_entries b JOIN bot_funds f ON f.id=b.fund_id
    WINDOW base AS (PARTITION BY b.fund_id ORDER BY b.id)
), bot_matches AS (
    SELECT match_id, game, sum(delta+held_delta) FILTER (WHERE kind IN ('payment','receipt')) AS net,
           sum(held_delta) AS pending, count(*) FILTER (WHERE kind='lock') AS locks
    FROM bot_book GROUP BY match_id,game
), bot_expected AS (
    SELECT id AS match_id, game, first_user_id AS player, status='held' AS active,
        CASE status WHEN 'refunded' THEN 0 WHEN 'paid' THEN -amount ELSE amount END AS net
    FROM vietcoin_wagers WHERE bot_funded
    UNION ALL
    SELECT match_id, game, min(user_id),bool_or(status='held'),sum(committed-payout)
    FROM lieng_wagers WHERE bot_funded GROUP BY match_id,game
), issues AS (
    SELECT 'balance' AS reason, u.id AS user_id, e.id::text AS reference,
           u.vietcoin_balance - coalesce(e.balance_after, starting_balance) AS difference
    FROM users u CROSS JOIN defaults LEFT JOIN ledger e ON e.user_id = u.id AND e.next_id IS NULL
    WHERE u.vietcoin_balance <> coalesce(e.balance_after, starting_balance)
       OR u.vietcoin_balance NOT BETWEEN 0 AND :maximum

    UNION ALL
    SELECT 'ledger', e.user_id, e.id::text,
           e.balance_after - e.delta - coalesce(e.previous_balance,
              CASE WHEN e.kind IN ('opening', 'welcome') THEN 0 ELSE starting_balance END)
    FROM ledger e JOIN users u ON u.id = e.user_id CROSS JOIN defaults
    WHERE e.balance_after - e.delta <> coalesce(e.previous_balance,
              CASE WHEN e.kind IN ('opening', 'welcome') THEN 0 ELSE starting_balance END)
       OR e.balance_after < 0
       OR (e.kind = 'welcome' AND (u.is_admin OR e.delta <> :welcome OR e.previous_balance IS NOT NULL))
       OR (e.kind IN ('opening', 'funding') AND NOT u.is_admin)
       OR (e.kind = 'transfer') <> (e.transfer_id IS NOT NULL)
       OR (e.kind = 'transfer' AND e.event_key <> 'transfer:' || e.transfer_id ||
              CASE WHEN e.delta > 0 THEN ':in' ELSE ':out' END)

    UNION ALL
    -- A closed account no longer has ledger rows. Its surviving counterparty still must match.
    SELECT 'transfer', p.user_id, t.id::text, coalesce(e.delta, 0) - p.delta
    FROM vietcoin_transfers t
    CROSS JOIN LATERAL (VALUES
        (t.sender_id, t.sender_account, -t.amount, 'out'),
        (t.recipient_id, t.recipient_account, t.amount, 'in')
    ) p(user_id, account, delta, direction)
    JOIN users u ON u.id = p.user_id
    LEFT JOIN vietcoin_accounts a ON a.user_id = u.id
    LEFT JOIN vietcoin_entries e ON e.event_key = 'transfer:' || t.id || ':' || p.direction
    WHERE t.amount <= 0 OR t.sender_id = t.recipient_id OR a.number IS DISTINCT FROM p.account
       OR e.user_id IS DISTINCT FROM u.id OR e.transfer_id IS DISTINCT FROM t.id
       OR e.kind <> 'transfer' OR e.delta <> p.delta

    UNION ALL
    SELECT 'wager', w.user_id, w.match_id,
           coalesce(g.returned, 0) - coalesce(g.held, 0) - (w.returned - w.held)
    FROM expected w LEFT JOIN game_entries g USING (user_id, game, match_id)
    WHERE coalesce(g.held, 0) <> w.held OR coalesce(g.returned, 0) <> w.returned

    UNION ALL
    SELECT 'wager', coalesce(min(user_id), 0), match_id::text, sum(committed - payout)
    FROM lieng_wagers
    WHERE game = 'phom' AND reserved = 0 AND NOT bot_funded
    GROUP BY match_id HAVING sum(committed - payout) <> 0

    UNION ALL
    SELECT 'bot', b.admin_id, b.event_key, b.balance_after-b.prior_cash-b.delta
    FROM bot_book b
    WHERE b.balance_after<>b.prior_cash+b.delta OR b.held_after<>b.prior_held+b.held_delta
       OR (b.kind='lock' AND (b.held_after>b.credit_limit OR b.credit_limit IS NULL))

    UNION ALL
    SELECT 'bot', f.admin_id, f.id::text, f.balance-coalesce(b.balance_after,0)
    FROM bot_funds f LEFT JOIN bot_book b ON f.id=b.fund_id AND b.next_id IS NULL
    LEFT JOIN (SELECT fund_id,sum(delta) AS given FROM bot_book WHERE kind='bot_grant' GROUP BY fund_id) a ON a.fund_id=f.id
    WHERE b.balance_after IS DISTINCT FROM f.balance OR b.held_after IS DISTINCT FROM f.held
       OR f.match_id IS DISTINCT FROM b.match_id OR f.granted IS DISTINCT FROM a.given

    UNION ALL
    SELECT 'treasury', coalesce(b.admin_id,e.user_id),coalesce(b.event_key,e.event_key),coalesce(b.delta,0)+coalesce(e.delta,0)
    FROM (SELECT * FROM bot_book WHERE kind IN ('bot_grant','bot_return','bot_profit')) b
    FULL JOIN (SELECT * FROM vietcoin_entries WHERE kind IN ('bot_grant','bot_return','bot_profit')) e USING (event_key)
    WHERE e.user_id IS DISTINCT FROM b.admin_id OR b.kind IS DISTINCT FROM e.kind OR b.game IS DISTINCT FROM e.game
       OR b.bot_id IS DISTINCT FROM (e.counterparty->>'botId') OR e.delta<>-b.delta

    UNION ALL
    SELECT 'bot', coalesce(w.player,0),coalesce(w.match_id,b.match_id)::text, coalesce(b.net,0)-coalesce(w.net,0)
    FROM bot_expected w FULL JOIN bot_matches b USING(match_id,game)
    WHERE w.match_id IS NULL OR b.match_id IS NULL OR b.locks=0
        OR CASE WHEN w.active AND w.game='phom' THEN b.pending<0 OR coalesce(b.net,0)<>w.net
                WHEN w.active THEN b.pending<=0 ELSE b.pending<>0 OR coalesce(b.net,0)<>w.net END

    UNION ALL
    SELECT 'bonus', e.user_id, e.event_key,e.delta+coalesce(other.delta,0)
    FROM accounting_wallet_entries e
    LEFT JOIN accounting_wallet_entries other ON other.event_key=e.event_key||':out'
    WHERE e.kind='guest_win' AND (other.kind IS DISTINCT FROM 'guest_reward' OR e.delta<>-other.delta OR e.game IS DISTINCT FROM other.game)

    UNION ALL
    -- Review possible bonus farming without automatically penalizing a shared network.
    SELECT 'cluster', t.recipient_id, count(DISTINCT t.sender_id)::text, null
    FROM vietcoin_transfers t JOIN vietcoin_entries e ON e.user_id = t.sender_id AND e.kind = 'welcome'
    WHERE t.created_at >= now() - interval '24 hours'
      AND t.created_at BETWEEN e.created_at AND e.created_at + interval '1 hour'
    GROUP BY t.recipient_id HAVING count(DISTINCT t.sender_id) >= 3
)
SELECT (SELECT count(*) FROM users) AS wallets, ((SELECT count(*) FROM ledger)+(SELECT count(*) FROM bot_book)) AS entries,
       (SELECT count(*) FROM issues) AS total,
       (SELECT coalesce(json_agg(sample), '[]') FROM (
            SELECT reason, user_id AS "userId", reference, difference FROM issues
            ORDER BY reason, user_id DESC, reference DESC LIMIT 20
       ) sample) AS findings
