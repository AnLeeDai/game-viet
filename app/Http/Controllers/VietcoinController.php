<?php

namespace App\Http\Controllers;

use App\Arcade\GameBots;
use App\Arcade\Vietcoin;
use App\Arcade\VietcoinAccountant;
use App\Arcade\VietcoinStatement;
use App\Lieng\Loans;
use App\Models\VietcoinAccount;
use App\Models\VietcoinEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class VietcoinController extends Controller
{
    public function heartbeat(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $id = $request->validate(['id' => ['required', 'uuid']])['id'];
        foreach (array_keys(GameBots::ROSTERS) as $game) {
            $key = in_array($game, ['lieng', 'phom', 'poker'], true) ? 'hand' : 'match';
            if ($request->session()->get("{$game}.{$key}.id") === $id) {
                return response()->json(null, Vietcoin::renewSolo($user->id, $game, $id) ? 204 : 409);
            }
        }

        return response()->json(null, 409);
    }

    public function exitSolo(Request $request, Vietcoin $wallet): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $match = $request->validate(['id' => ['required', 'uuid']])['id'];
        $wallet->exitSolo($user->id, $match);
        foreach (['phom', 'lieng', 'poker'] as $game) {
            if ($request->session()->get($game.'.hand.id') === $match) {
                $request->session()->forget([$game.'.hand', $game.'.owner']);
            }
        }

        return response()->json(null, 204);
    }

    public function index(Request $request, Vietcoin $wallet, VietcoinStatement $statement, Loans $loans): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $account = VietcoinAccount::numberFor($user->id);
        $direction = match ($request->query('direction')) {
            'in' => 'in',
            'out' => 'out',
            default => 'all',
        };
        $outstanding = $loans->outstanding($user);

        return Inertia::render('vietcoin', [
            'account' => VietcoinStatement::party($user->name, $user->id, $account),
            ...$statement->page($user, $account, $direction),
            'csrfToken' => $request->session()->token(),
            'maxTransfer' => Vietcoin::MAX_BALANCE,
            'totals' => VietcoinAccountant::totals($user->id),
            'openingBalance' => VietcoinEntry::query()->where('user_id', $user->id)
                ->whereIn('kind', ['opening', 'welcome'])->oldest('id')->value('delta') ?? Vietcoin::LEGACY_OPENING_BALANCE,
            'guestReward' => $user->is_admin ? null : ($wallet->guestReward($request)['amount'] ?? null),
            'claimStatus' => $request->session()->get('vietcoin.claimStatus'),
            'liengLoans' => $outstanding,
            'debtBalance' => array_sum(array_map(fn (array $loan): int => $loan['borrowed'] ? $loan['amount'] : 0, $outstanding)),
        ]);
    }

    public function repayLiengLoan(Request $request, string $loan, Loans $loans): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $loans->repay($user, $loan);

        return to_route('vietcoin.index');
    }

    public function previewTransfer(Request $request, Vietcoin $wallet): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $details = $this->transferDetails($request);
        $recipient = $wallet->previewTransfer($user, $details['account'], $details['amount']);

        return response()->json([
            'requestId' => (string) Str::uuid(),
            'recipient' => VietcoinStatement::party($recipient->name, $recipient->id, $details['account']),
            'amount' => $details['amount'],
            'note' => $details['note'],
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function transfer(Request $request, Vietcoin $wallet): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $details = $this->transferDetails($request);
        $requestId = $request->validate(['requestId' => ['required', 'uuid']])['requestId'];

        $result = $wallet->transfer($user, strtolower($requestId), $details['account'], $details['amount'], $details['note']);
        $transfer = $result['transfer'];

        return response()->json([
            'reference' => VietcoinStatement::transferReference($transfer),
            'recipient' => VietcoinStatement::party($transfer->recipient_name, $transfer->recipient_id, $transfer->recipient_account),
            'amount' => $transfer->amount,
            'note' => $transfer->note,
            'walletBalance' => $result['balance'],
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function claim(Request $request, Vietcoin $wallet): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $claimed = $wallet->claimGuest($request, $user);

        return to_route('vietcoin.index')->with('vietcoin.claimStatus', $claimed
            ? 'Đã cộng Vietcoin vào ví của bạn.'
            : 'Phần thưởng khách đã được nhận hoặc không còn khả dụng.');
    }

    /** @return array{account: string, amount: int, note: ?string} */
    private function transferDetails(Request $request): array
    {
        $details = $request->validate([
            'account' => ['required', 'string', 'regex:/^[0-9]{12}$/D'],
            'amount' => ['required', 'integer:strict', 'min:1', 'max:'.Vietcoin::MAX_BALANCE],
            'note' => ['nullable', 'string', 'max:140'],
        ], [
            'account.required' => 'Nhập số tài khoản người nhận.',
            'account.regex' => 'Số tài khoản Vietcoin có 12 chữ số.',
            'amount.integer' => 'Nhập số Vietcoin nguyên lớn hơn 0.',
            'amount.min' => 'Số tiền chuyển phải lớn hơn 0.',
            'amount.max' => 'Số tiền vượt giới hạn chuyển khoản.',
            'note.max' => 'Nội dung chuyển khoản tối đa 140 ký tự.',
        ]);

        return [
            'account' => $details['account'],
            'amount' => $details['amount'],
            'note' => $details['note'] ?? null,
        ];
    }
}
