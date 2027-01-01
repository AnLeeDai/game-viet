<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Pgsql;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminEventsController extends Controller
{
    public function __invoke(): StreamedResponse
    {
        return response()->stream(function (): void {
            // Keep at least two of the three Render workers available for play.
            // A single-threaded development server also needs the polling path.
            $lock = fopen(storage_path('framework/cache/admin-events.lock'), 'c');
            if (! $lock || (PHP_SAPI === 'cli-server' && (int) getenv('PHP_CLI_SERVER_WORKERS') < 3) || ! flock($lock, LOCK_EX | LOCK_NB)) {
                echo "data: poll\n\n";

                return;
            }
            $pdo = DB::connection()->getPdo();
            if (! $pdo instanceof Pgsql) {
                echo "data: poll\n\n";

                return;
            }

            // Only signal a refresh. The normal admin route rechecks permissions
            // before it returns any balances or account details.
            $previous = ignore_user_abort(true);
            try {
                $pdo->exec('LISTEN gameviet_admin');
                $this->send("retry: 1000\ndata: ready");
                $until = microtime(true) + 22;
                while (! connection_aborted() && microtime(true) < $until) {
                    $change = $pdo->getNotify(PDO::FETCH_ASSOC, 2000);
                    $this->send($change === false ? ': heartbeat' : 'data: refresh');
                }
            } finally {
                $pdo->exec('UNLISTEN gameviet_admin');
                fclose($lock);
                ignore_user_abort((bool) $previous);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function send(string $message): void
    {
        echo $message."\n\n";
        if (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_FLUSHABLE)) {
            ob_flush();
        }
        flush();
    }
}
