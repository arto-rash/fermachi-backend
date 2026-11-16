<?php

namespace App\Console\Commands;

use App\Models\AiConversation;
use App\Models\User;
use App\Services\Ai\Agent;
use App\Services\Ai\AiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Runs Köməkçi on tests/ai-eval/cases.json against the real model and checks
 * which tool it reached for. Manual (it spends OpenRouter credit), never in
 * CI. Everything it writes is rolled back.
 *
 *   php artisan ai:eval --model=anthropic/claude-haiku-5.5 --phone=501000002
 */
class AiEval extends Command
{
    protected $signature = 'ai:eval {--model= : OpenRouter model id (default: ai.model)} {--phone=501000002 : the farmer to act as} {--limit=0 : run only the first N cases}';

    protected $description = 'Check Köməkçi tool choice on the eval cases (spends model credit)';

    public function handle(Agent $agent, AiService $ai): int
    {
        if ($m = $this->option('model')) {
            config(['ai.model' => $m]);
        }
        config(['ai.agent_enabled' => true]);
        $user = User::where('phone', 'like', '%'.$this->option('phone'))->firstOrFail();
        $cases = json_decode((string) file_get_contents(base_path('tests/ai-eval/cases.json')), true);
        if ((int) $this->option('limit') > 0) {
            $cases = array_slice($cases, 0, (int) $this->option('limit'));
        }
        $today = now('Asia/Baku')->toDateString();
        $tomorrow = now('Asia/Baku')->addDay()->toDateString();
        $before = $ai->usage()['usage'];
        $pass = 0;
        $rows = [];

        foreach ($cases as $case) {
            $calls = [];
            $text = '';
            DB::beginTransaction();
            try {
                $conv = AiConversation::create(['user_id' => $user->id]);
                $conv->messages()->create(['role' => 'user', 'content' => $case['say']]);
                $res = $agent->run($conv->fresh(), function () {}, function (string $name, array $args) use (&$calls) {
                    $calls[] = [$name, $args];
                });
                $text = $res['text'];
            } catch (\Throwable $e) {
                $text = 'ERROR '.$e->getMessage();
            } finally {
                DB::rollBack();
            }

            $want = $case['tool'];
            $ok = $want === null
                ? ! collect($calls)->contains(fn ($c) => str_starts_with($c[0], 'draft_'))
                : collect($calls)->contains(function ($c) use ($want, $case, $today, $tomorrow) {
                    if ($c[0] !== $want && ! ($want === 'list_my_jobs' && $c[0] === 'get_job')) {
                        return false;
                    }
                    foreach ($case['args'] ?? [] as $k => $v) {
                        $v = is_string($v) ? str_replace(['{today}', '{tomorrow}'], [$today, $tomorrow], $v) : $v;
                        if (! isset($c[1][$k]) || (is_numeric($v) ? (float) $c[1][$k] !== (float) $v : $c[1][$k] !== $v)) {
                            return false;
                        }
                    }

                    return true;
                });
            $pass += $ok ? 1 : 0;
            $rows[] = [$ok ? 'ok' : 'MISS', mb_strimwidth($case['say'], 0, 40, '…'), collect($calls)->map(fn ($c) => $c[0].' '.json_encode($c[1], JSON_UNESCAPED_UNICODE))->implode(' | ') ?: '-', mb_strimwidth(str_replace("\n", ' ', $text), 0, 70, '…')];
        }

        $this->table(['', 'said', 'tools', 'reply'], $rows);
        $after = $ai->usage()['usage'];
        $cost = $before !== null && $after !== null ? round($after - $before, 4) : null;
        $this->info(sprintf('%s: %d/%d passed%s', config('ai.model'), $pass, count($cases), $cost !== null ? ", spent \${$cost} (".round($cost / max(1, count($cases)), 4).' per case)' : ''));

        return self::SUCCESS;
    }
}
