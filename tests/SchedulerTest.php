<?php
declare(strict_types=1);

namespace LibreriePersonali\Tests;

use LibreriePersonali\Scheduler\CronDriver;
use LibreriePersonali\Scheduler\Job;
use LibreriePersonali\Scheduler\SchedulerException;
use LibreriePersonali\Scheduler\Target;
use LibreriePersonali\Scheduler\WindowsDriver;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', dirname(__DIR__)) . '/.tmp/lp-sched-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bin', 0777, true);
    }

    private function target(): Target
    {
        return new Target('Test App', $this->root, [
            new Job('worker', 'Worker', 'bin/worker.php', '* * * * *'),
            new Job('purge', 'Purge', 'bin/purge.php', '23 3 * * *'),
        ], 'TestApp-', 'ta-job', ['APP_ENV' => 'production']);
    }

    /** @return array{0:CronDriver,1:object} */
    private function cron(string $initial = ''): array
    {
        $state = new \stdClass();
        $state->tab = $initial;
        $driver = new CronDriver($this->target(), static function (array $args, string $input) use ($state): array {
            if ($args === ['-l']) return $state->tab === '' ? [1, "no crontab for x\n"] : [0, $state->tab];
            $state->tab = $input;
            return [0, ''];
        }, true);
        return [$driver, $state];
    }

    public function testSaveWritesManagedBlockAndKeepsOtherLines(): void
    {
        [$cron, $state] = $this->cron("MAILTO=a\n0 1 * * * /usr/bin/other\n");
        $cron->save(['enabled' => ['purge' => '1'], 'expressions' => ['purge' => '5  4 * * *']]);
        $this->assertStringContainsString("0 1 * * * /usr/bin/other\n", $state->tab);
        $this->assertStringContainsString("# BEGIN Test App (managed)\n5 4 * * * APP_ENV=production /usr/bin/php {$this->root}/bin/purge.php >> {$this->root}/var/log/purge.log 2>&1 # ta-job:purge\n# END Test App (managed)\n", $state->tab);
        $view = $cron->view();
        $this->assertSame(['purge'], array_values(array_map(fn($j) => $j['id'], array_filter($view['jobs'], fn($j) => $j['enabled']))));
    }

    public function testOnlyFilterKeepsJobsOutsideFilter(): void
    {
        [$cron, $state] = $this->cron();
        $cron->save(['enabled' => ['worker' => '1', 'purge' => '1'], 'expressions' => ['worker' => '* * * * *', 'purge' => '0 2 * * *']]);
        $cron->save(['enabled' => [], 'expressions' => []], ['purge']);
        $this->assertStringContainsString('ta-job:worker', $state->tab);
        $this->assertStringNotContainsString('ta-job:purge', $state->tab);
    }

    public function testRejectsInvalidExpressionAndUnknownJob(): void
    {
        [$cron] = $this->cron();
        $this->expectException(SchedulerException::class);
        $cron->save(['enabled' => ['purge' => '1'], 'expressions' => ['purge' => '1 2 3; rm -rf /']]);
    }

    public function testRejectsUnknownJobKey(): void
    {
        [$cron] = $this->cron();
        $this->expectException(SchedulerException::class);
        $cron->save(['enabled' => ['evil' => '1'], 'expressions' => []]);
    }

    public function testExternalEntryIsDetectedAndCanBeOverridden(): void
    {
        [$cron, $state] = $this->cron("*/5 * * * * /usr/bin/php {$this->root}/bin/worker.php >/dev/null\n");
        $row = $cron->view()['jobs'][0];
        $this->assertTrue($row['external_only']);
        $this->assertTrue($row['can_override']);
        $cron->save(['override_job' => 'worker']);
        $this->assertStringContainsString('# */5 * * * *', $state->tab);
        $this->assertStringContainsString('*/5 * * * * APP_ENV=production', $state->tab);
    }

    public function testOthersListsUnmanagedEntries(): void
    {
        [$cron] = $this->cron("# c\n0 1 * * * /usr/bin/other\n");
        $this->assertSame([['schedule' => '0 1 * * *', 'command' => '/usr/bin/other']], $cron->others());
    }

    public function testWindowsViewIncludesUnregisteredJobs(): void
    {
        $win = new WindowsDriver($this->target(), static function (array $args): string {
            return json_encode([['id' => 'purge', 'enabled' => true, 'interval' => null, 'time' => '03:23', 'next_run' => '2026-12-14 03:23:00']]);
        });
        $view = $win->view();
        $this->assertTrue($view['missing']);
        $byId = array_column($view['jobs'], null, 'id');
        $this->assertTrue($byId['purge']['registered']);
        $this->assertFalse($byId['worker']['registered']);
        $this->assertSame('Ogni giorno alle 03:23', $byId['purge']['current']);
        $this->assertStringContainsString('TestApp-', $win->verifyCommand());
    }

    public function testWindowsSaveValidatesInput(): void
    {
        $calls = [];
        $win = new WindowsDriver($this->target(), static function (array $args) use (&$calls): string { $calls[] = $args; return ''; });
        $win->save(['job' => 'purge', 'enabled' => '1', 'schedule' => 'daily', 'at' => '04:15']);
        $this->assertContains('04:15', $calls[0]);
        $this->expectException(SchedulerException::class);
        $win->save(['job' => 'purge', 'schedule' => 'daily', 'at' => '25:99']);
    }

    public function testJobAndTargetRejectUnsafeValues(): void
    {
        $this->expectException(SchedulerException::class);
        new Job('ok', 'x', 'bin/../../etc/passwd');
    }

    public function testSharedScriptJobsAreToldApartByArguments(): void
    {
        $t = new Target('Agent', $this->root, [
            new Job('discover', 'D', 'bin/crawl.php', '*/5 * * * *', '', 'discover'),
            new Job('import', 'I', 'bin/crawl.php', '* * * * *', '', 'import'),
        ], 'Agent-', 'fa-job');
        $tab = "*/5 * * * * /usr/bin/php {$this->root}/bin/crawl.php discover >> /dev/null\n";
        $cron = new CronDriver($t, static fn(array $a, string $i): array => $a === ['-l'] ? [0, $tab] : [0, ''], true);
        $byId = array_column($cron->view()['jobs'], null, 'id');
        $this->assertTrue($byId['discover']['external_only']);
        $this->assertFalse($byId['import']['enabled'], json_encode($byId['import']));
    }

    public function testExecJobsNullLogAndPlatformFilter(): void
    {
        $t = new Target('Site', $this->root, [
            new Job('clean', 'Clean', 'scripts/clean.sh', '3 3 * * *', '', '', 'exec', 'null', 'linux'),
            new Job('tokens', 'Tokens', 'scripts/tokens.php', '5 * * * *', '', '', 'php', 'logs/tokens.log'),
            new Job('win', 'Win', 'scripts/win.php', '0 1 * * *', '', '', 'php', '', 'windows'),
        ], 'Site-', 'site-job');
        $state = new \stdClass();
        $state->tab = '';
        $cron = new CronDriver($t, static function (array $a, string $i) use ($state): array {
            if ($a === ['-l']) return [1, "no crontab for x\n"];
            $state->tab = $i;
            return [0, ''];
        }, true);
        $this->assertSame(['clean', 'tokens'], array_column($cron->view()['jobs'], 'id'));
        $cron->save(['enabled' => ['clean' => '1', 'tokens' => '1'], 'expressions' => ['clean' => '3 3 * * *', 'tokens' => '5 * * * *']]);
        $this->assertStringContainsString("3 3 * * * {$this->root}/scripts/clean.sh >/dev/null 2>&1 # site-job:clean", $state->tab);
        $this->assertStringContainsString("5 * * * * /usr/bin/php {$this->root}/scripts/tokens.php >> {$this->root}/logs/tokens.log 2>&1 # site-job:tokens", $state->tab);
        $win = new WindowsDriver($t, static fn(array $a): string => '[]');
        $this->assertSame(['tokens', 'win'], array_column($win->view()['jobs'], 'id'));
    }

    public function testManifestRoundTrip(): void
    {
        $t = $this->target();
        $again = \LibreriePersonali\Scheduler\Manifest::fromArray(json_decode(json_encode(\LibreriePersonali\Scheduler\Manifest::toArray($t)), true), '/other/root');
        $this->assertSame(array_keys($t->jobs), array_keys($again->jobs));
        $this->assertSame('/other/root', $again->root);
        $this->assertSame($t->cronMarker, $again->cronMarker);
    }

    public function testMacOsCrontabOutputIsHandled(): void
    {
        $t = $this->target();
        $cron = new CronDriver($t, static function (array $args, string $input): array {
            if ($args === ['-l']) return [1, "crontab: no crontab for username\n"];
            return [0, ''];
        }, true);
        $view = $cron->view();
        $this->assertTrue($view['available']);
        $this->assertSame('', $view['error']);
        $this->assertCount(2, $view['jobs']);
    }
}
