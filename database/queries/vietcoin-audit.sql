-- A single PostgreSQL snapshot keeps concurrent settlements and both transfer legs consistent.
WITH defaults AS (
    SELECT cast(:legacy AS bigint) AS starting_balance
), ledger AS (
    SELECT user_id, id, kind, delta, balance_after, event_key, transfer_id,
           lag(balance_after) OVER wallet AS previous_balance,
           lead(id) OVER wallet AS next_id
    FROM vietcoin_entries
    WINDOW wallet AS (PARTITION BY user_id ORDER BY id)
), game_entries AS (
    SELECT user_id, game, split_part(event_key, ':', 2) AS match_id,
           -sum(CASE WHEN kind = 'hold' THEN delta ELSE 0 END) AS held,
           sum(CASE WHEN kind <> 'hold' THEN delta ELSE 0 END) AS returned
    FROM vietcoin_entries
    WHERE kind IN ('hold', 'win', 'refund', 'stake_return')
    GROUP BY user_id, game, split_part(event_key, ':', 2)
), expected AS (
    SELECT p.user_id, w.game, w.id::text AS match_id, w.amount AS held,
           CASE WHEN w.status = 'refunded' THEN w.amount
                WHEN w.status <> 'held' AND w.winner_id = p.user_id THEN 2 * w.amount
                ELSE 0 END AS returned
    FROM vietcoin_wagers w
    CROSS JOIN LATERAL (VALUES (w.first_user_id), (w.second_user_id)) p(user_id)
    WHERE p.user_id IS NOT NULL AND w.first_user_id IS NOT NULL AND w.second_user_id IS NOT NULL
    UNION ALL
    SELECT user_id, 'lieng', match_id::text, reserved,
           CASE WHEN status = 'held' THEN 0 ELSE reserved - committed + payout END
    FROM lieng_wagers WHERE user_id IS NOT NULL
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
    WHERE g.held IS DISTINCT FROM w.held OR g.returned IS DISTINCT FROM w.returned

    UNION ALL
    -- Review possible bonus farming without automatically penalizing a shared network.
    SELECT 'cluster', t.recipient_id, count(DISTINCT t.sender_id)::text, null
    FROM vietcoin_transfers t JOIN vietcoin_entries e ON e.user_id = t.sender_id AND e.kind = 'welcome'
    WHERE t.created_at >= now() - interval '24 hours'
      AND t.created_at BETWEEN e.created_at AND e.created_at + interval '1 hour'
    GROUP BY t.recipient_id HAVING count(DISTINCT t.sender_id) >= 3
)
SELECT (SELECT count(*) FROM users) AS wallets, (SELECT count(*) FROM ledger) AS entries,
       (SELECT count(*) FROM issues) AS total,
       (SELECT coalesce(json_agg(sample), '[]') FROM (
            SELECT reason, user_id AS "userId", reference, difference FROM issues
            ORDER BY reason, user_id DESC, reference DESC LIMIT 20
       ) sample) AS findings
