<?php

declare(strict_types=1);

namespace ComposeManager\Tests;

use PluginTests\TestCase;

require_once '/usr/local/emhttp/plugins/compose.manager/include/TerminalSession.php';

class TerminalSessionTest extends TestCase
{
    /** @var resource|null */
    private $process;
    private string $id;
    private string $file;
    private string $directory;
    /** @var string[] */
    private array $operationFiles = [];
    /** @var resource[] */
    private array $pipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->createTempDir();
        $_POST['trackOperation'] = '1';
        $operations = [];
        \composeTrackUiCommand([], 'terminal-session', $operations);
        $this->id = $operations['terminal-session'];
        $this->file = \composeUiOperationFile('terminal-session', $this->id);
    }

    /** @param string[] $operations */
    private function launch(string $command, array $operations = [], string $log = '', bool $follow = false): void
    {
        $script = dirname(__DIR__, 2) . '/source/compose.manager/scripts/compose_terminal_session.sh';
        $this->process = proc_open(['setsid', 'bash', $script, $this->file, $command, $log, ...($follow ? ['--follow-logs'] : []), ...$operations], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $this->pipes);
        $this->assertIsResource($this->process);
        fclose($this->pipes[0]);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] !== 'queued');
    }

    private function waitFor(callable $condition, int $attempts = 300): void
    {
        for ($i = 0; $i < $attempts; $i++) {
            if ($condition()) {
                return;
            }
            usleep(10000);
        }
        $this->fail('Timed out waiting for isolated terminal process.');
    }

    private function detach(): void
    {
        // The Unraid file wrapper does not implement nonblocking stream options.
        \PluginTests\StreamWrapper\UnraidStreamWrapper::unregister();
        try {
            \composeDetachTerminalSession($this->id);
        } finally {
            \PluginTests\StreamWrapper\UnraidStreamWrapper::register();
        }
    }

    public function testClosingViewerDoesNotKillCommandAndPreservesOutputAndFailure(): void
    {
        $this->launch('echo started; sleep 1; echo finished; exit 7', [], $this->directory . '/last_cmd.log');
        $session = \composeReadTerminalSession($this->id);
        $viewer = proc_open(['tail', '--pid=' . $session['pid'], '-f', $this->directory . '/last_cmd.log'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($viewer);
        proc_terminate($viewer);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($viewer);
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertSame(7, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertSame("started\r\nfinished\r\n", file_get_contents($this->directory . '/last_cmd.log'));
        $this->assertSame("started\r\nfinished\r\n", file_get_contents($this->file . '.log'));
    }

    public function testManagedCommandHasTerminalOutputAndPreservesAnsiProgress(): void
    {
        $this->launch('[[ -t 1 && -t 2 && $TERM == xterm-256color ]] || exit 9; printf "\\033[32mprogress\\033[0m\\rfinished\\n"');
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertSame(0, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertSame("\033[32mprogress\033[0m\rfinished\r\n", file_get_contents($this->file . '.log'));
    }

    public function testNativeDetachUsesOwnedPtyAndCompletesWithoutStoppingExternalWork(): void
    {
        $external = proc_open(['sleep', '30'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($external);
        try {
            $this->launch('[[ -t 0 && -t 1 && -t 2 ]] || exit 9; stty -echo -icanon; printf "\\033[32md\\033[0m Detach\\n"; IFS= read -r -n 1 key; [[ $key == d ]]', [], '', true);
            $this->waitFor(fn() => is_file($this->file . '.detach-ready'));
            $this->detach();
            $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
            $receipt = \composeReadTerminalSession($this->id);
            $this->assertSame(0, $receipt['exitCode']);
            $this->assertTrue($receipt['detached']);
            $this->assertTrue(proc_get_status($external)['running']);
            clearstatcache();
            $this->assertFileDoesNotExist($this->file . '.input');
            $this->detach();
        } finally {
            proc_terminate($external);
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($external);
        }
    }

    public function testDetachBeforeNativeMenuIsRejectedWithoutSignallingCommand(): void
    {
        $this->launch('sleep 30', [], '', true);
        try {
            $this->detach();
            $this->fail('A native menu is required before sending input.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('not advertised native detach', $error->getMessage());
        }
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->assertFileDoesNotExist($this->file . '.detach-requested');
    }

    public function testDetachIsIdempotentAndDoesNotKillUnresponsiveFollower(): void
    {
        $this->launch('printf "d Detach\\n"; sleep 30', [], '', true);
        $this->waitFor(fn() => is_file($this->file . '.detach-ready'));
        $this->detach();
        $this->detach();
        usleep(100000);
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->assertFileExists($this->file . '.detach-requested');
    }

    public function testDetachRejectsAlteredOwnershipEvenAfterMenuAppears(): void
    {
        $this->launch('printf "d Detach\\n"; sleep 30', [], '', true);
        $this->waitFor(fn() => is_file($this->file . '.detach-ready'));
        $original = file_get_contents($this->file);
        $receipt = \composeReadTerminalSession($this->id);
        $receipt['started'] = '0';
        file_put_contents($this->file, json_encode($receipt));
        try {
            $this->detach();
            $this->fail('Reused process identity must not receive input.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('identity changed', $error->getMessage());
        } finally {
            file_put_contents($this->file, $original);
        }
        $this->assertFileDoesNotExist($this->file . '.detach-requested');
    }

    public function testPtyOutputArrivesBeforeTheCommandCompletes(): void
    {
        $this->launch('printf "\\033[32mfirst\\033[0m\\r"; sleep 1; printf "finished\\n"');
        $this->waitFor(function () {
            clearstatcache(true, $this->file . '.log');
            return is_file($this->file . '.log') && filesize($this->file . '.log') > 0;
        });
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->assertStringContainsString("\033[32mfirst\033[0m\r", file_get_contents($this->file . '.log'));
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertStringEndsWith("finished\r\n", file_get_contents($this->file . '.log'));
    }

    public function testSocketPathFollowsTheActiveNginxRoute(): void
    {
        $config = $this->directory . '/locations.conf';
        $path = fn() => \composeTtydSocketPath('compose_log_web', '/var/tmp/', $config);

        $this->assertSame('/var/tmp/compose_log_web.sock', $path(), 'missing config');

        // Unraid 6.12.0 to 7.4.1
        file_put_contents($config, 'proxy_pass http://unix:/var/tmp/$1.sock:/$2;');
        $this->assertSame('/var/tmp/compose_log_web.sock', $path());

        // Unraid 7.4.2
        file_put_contents($config, 'proxy_pass http://unix:/var/tmp/webgui-terminal-$1.sock:/$2;');
        $this->assertSame('/var/tmp/webgui-terminal-compose_log_web.sock', $path());
    }

    public function testSocketCreatedDuringLastIntervalIsCheckedAtDeadline(): void
    {
        $socketName = 'compose_test_boundary_' . bin2hex(random_bytes(8));
        $socketPath = \composeTtydSocketPath($socketName, sys_get_temp_dir());
        $child = proc_open(['bash', '-c', 'sleep 0.1; touch ' . escapeshellarg($socketPath)], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($child);
        fclose($pipes[0]);
        try {
            $this->assertTrue(\waitForTtydSocket($socketName, 600, 1000, sys_get_temp_dir()));
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($child);
            if (is_file($socketPath)) unlink($socketPath);
        }
    }

    public function testFallbackOutputIsIncrementalBoundedAndResetsAfterRotation(): void
    {
        file_put_contents($this->file . '.log', str_repeat('x', 70000));
        $first = \composeReadTerminalOutput($this->id, 0, 0);
        $this->assertSame(65536, strlen(base64_decode($first['data'])));
        $this->assertTrue($first['remaining']);
        $second = \composeReadTerminalOutput($this->id, $first['offset'], $first['generation']);
        $this->assertSame(4464, strlen(base64_decode($second['data'])));
        $this->assertFalse($second['remaining']);
        file_put_contents($this->file . '.log', "\033[32mnew\rprogress\033[0m\n");
        file_put_contents($this->file . '.log.generation', '1');
        $rotated = \composeReadTerminalOutput($this->id, 5, 0);
        $this->assertTrue($rotated['reset']);
        $this->assertSame(1, $rotated['generation']);
        $this->assertSame("\033[32mnew\rprogress\033[0m\n", base64_decode($rotated['data']));
    }

    public function testFallbackRejectsInvalidCursorAndSession(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \composeReadTerminalOutput($this->id, -1, 0);
    }

    public function testFallbackRejectsMissingOutputWithoutFalseSuccess(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('output is unavailable');
        \composeReadTerminalOutput($this->id, 0, 0);
    }

    public function testViewerRejectsInvalidRunningProcessReceipt(): void
    {
        file_put_contents($this->file, '{"state":"running"}');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid command process receipt');
        \composeConnectTerminalViewer($this->id);
    }

    public function testViewerRejectsCorruptProcessMetadataWithoutLaunchingAnotherListener(): void
    {
        file_put_contents($this->file, '{"state":"completed","exitCode":0}');
        file_put_contents($this->file . '.viewer.json', '{"pid":"invalid"}');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid viewer process receipt');
        \composeConnectTerminalViewer($this->id, true);
    }

    public function testStandaloneViewerRetriesReplaceOnlyTheOwnedListener(): void
    {
        file_put_contents($this->file, '{"state":"completed","exitCode":0}');
        file_put_contents($this->file . '.log', 'completed output');
        $bin = $this->directory . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/ttyd', "#!/bin/bash\ntouch \"\$4\"\nsleep 0.5\n");
        chmod($bin . '/ttyd', 0700);
        $code = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
            . '$id=' . var_export($this->id, true) . ';'
            . 'if (function_exists("composeStartTerminalSession") || function_exists("waitForTtydSocket"))'
            . 'throw new RuntimeException("Terminal dependencies were preloaded before the endpoint");'
            . '$_POST=["action"=>"connectTerminalViewer","session"=>$id];'
            . 'ob_start(); require ' . var_export(dirname(__DIR__, 2) . '/source/compose.manager/include/Exec.php', true) . ';'
            . '$response=json_decode(ob_get_clean(),true);'
            . 'if (($response["result"]??"")!=="success") throw new RuntimeException("Viewer endpoint failed");'
            . '$first=$response["viewer"];'
            . '$metadata=composeUiOperationFile("terminal-session",$id).".viewer.json";'
            . '$firstPid=json_decode(file_get_contents($metadata),true)["pid"];'
            . '$again=composeConnectTerminalViewer($id);'
            . '$samePid=json_decode(file_get_contents($metadata),true)["pid"];'
            . '$retry=composeConnectTerminalViewer($id,true);'
            . '$newPid=json_decode(file_get_contents($metadata),true)["pid"];'
            . 'usleep(800000);'
            . 'echo json_encode([$first,$again,$retry,$firstPid,$samePid,$newPid]);';
        $process = proc_open([PHP_BINARY, '-r', $code], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, null, array_merge(getenv(), ['PATH' => $bin . ':' . getenv('PATH')]));
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $result = json_decode(stream_get_contents($pipes[1]), true);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame(['ready' => true, 'connected' => false], $result[0]);
        $this->assertSame($result[0], $result[1]);
        $this->assertSame($result[0], $result[2]);
        $this->assertSame($result[3], $result[4]);
        $this->assertNotSame($result[3], $result[5]);
        $this->assertSame(['state' => 'completed', 'exitCode' => 0], \composeReadTerminalSession($this->id));
        $this->assertFileDoesNotExist(COMPOSE_TTYD_SOCKET_DIR . '/compose_action_' . $this->id . '.sock');
    }

    public function testStopCancelsRunningAndQueuedBulkReceiptsWithoutRunningNextCommand(): void
    {
        $operations = [];
        $first = \composeTrackUiCommand(['sh', '-c', 'sleep 30 & echo $! > ' . escapeshellarg($this->directory . '/child') . '; wait'], 'terminal-first', $operations);
        $second = \composeTrackUiCommand(['touch', $this->directory . '/should-not-exist'], 'terminal-second', $operations);
        foreach ($operations as $project => $id) {
            $this->operationFiles[] = \composeUiOperationFile($project, $id);
        }
        $this->launch(implode(' ', array_map('escapeshellarg', $first)) . '; ' . implode(' ', array_map('escapeshellarg', $second)), $this->operationFiles);
        $this->waitFor(fn() => is_file($this->directory . '/child'));
        $child = trim((string) file_get_contents($this->directory . '/child'));
        \composeStopTerminalSession($this->id);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertSame(143, \composeReadTerminalSession($this->id)['exitCode']);
        foreach ($this->operationFiles as $file) {
            $this->assertSame(['state' => 'completed', 'exitCode' => 143], json_decode((string) file_get_contents($file), true));
        }
        $this->assertFileDoesNotExist($this->directory . '/should-not-exist');
        $stat = @file_get_contents("/proc/$child/stat");
        $this->assertTrue($stat === false || str_contains($stat, ') Z '), 'Nested command must no longer be running.');
        \composeStopTerminalSession($this->id); // Completed stops are idempotent.
    }

    public function testStopRefusesReusedOrAlteredProcessIdentity(): void
    {
        $this->launch('sleep 30');
        $original = (string) file_get_contents($this->file);
        $session = json_decode($original, true);
        $session['started'] = '0';
        file_put_contents($this->file, json_encode($session));
        try {
            \composeStopTerminalSession($this->id);
            $this->fail('Changed process identity must not be signalled.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('identity changed', $error->getMessage());
        } finally {
            file_put_contents($this->file, $original);
        }
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
    }

    public function testStopLeavesUnrelatedProcessesRunning(): void
    {
        $unrelated = proc_open(['sleep', '30'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($unrelated);
        try {
            $this->launch('sleep 30');
            \composeStopTerminalSession($this->id);
            $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
            $this->assertTrue(proc_get_status($unrelated)['running']);
        } finally {
            proc_terminate($unrelated);
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($unrelated);
        }
    }

    public function testLoggedCancellationWaitsForDescendantBeforeCompletingReceipts(): void
    {
        $script = $this->directory . '/delayed-stop.sh';
        file_put_contents($script, "#!/bin/bash\ntrap '' TERM\necho ready > " .
            escapeshellarg($this->directory . '/ready') . "\nsleep 1\necho done > " .
            escapeshellarg($this->directory . '/cleaned') . "\n");
        $operations = [];
        $command = \composeTrackUiCommand(['bash', $script], 'delayed-stop', $operations);
        $operation = \composeUiOperationFile('delayed-stop', $operations['delayed-stop']);
        $this->operationFiles[] = $operation;
        $this->launch(implode(' ', array_map('escapeshellarg', $command)), [$operation], $this->directory . '/last_cmd.log');
        $this->waitFor(fn() => is_file($this->directory . '/ready'));
        \composeStopTerminalSession($this->id);
        usleep(100000);
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->assertSame('running', json_decode((string) file_get_contents($operation), true)['state']);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertFileExists($this->directory . '/cleaned');
        $this->assertSame(143, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertSame(143, json_decode((string) file_get_contents($operation), true)['exitCode']);
    }

    public function testStopRefusesQueuedSession(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not started yet');
        \composeStopTerminalSession($this->id);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('timeoutCancellationModes')]
    public function testCancellationDrainsTimeoutProcessGroupsBeforeCompleting(bool $ignoreTerm): void
    {
        $script = $this->directory . '/timeout-child.sh';
        $pidFile = $this->directory . '/timeout-child.pid';
        $cleaned = $this->directory . '/timeout-cleaned';
        file_put_contents($script, "#!/bin/bash\n"
            . ($ignoreTerm ? "trap '' TERM\n" : "trap 'sleep 1; touch " . escapeshellarg($cleaned) . "; exit 0' TERM\n")
            . "echo \$\$ > " . escapeshellarg($pidFile) . "\nwhile true; do sleep 0.1; done\n");
        $operations = [];
        $command = \composeTrackUiCommand(['timeout', '30', 'bash', $script], 'timeout-stop', $operations);
        $operation = \composeUiOperationFile('timeout-stop', $operations['timeout-stop']);
        $this->operationFiles[] = $operation;
        $this->launch(implode(' ', array_map('escapeshellarg', $command)), [$operation]);
        $this->waitFor(fn() => is_file($pidFile));
        $pid = trim(file_get_contents($pidFile));
        $session = \composeReadTerminalSession($this->id);
        $stat = file_get_contents("/proc/$pid/stat");
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        $this->assertNotSame((string) $session['pid'], $fields[2], 'GNU timeout must create a separate process group.');
        $this->assertNotSame((string) $session['pid'], $fields[3], 'PTY capture owns a separate session that cancellation must also drain.');
        \composeStopTerminalSession($this->id);
        usleep(100000);
        $this->assertSame('running', \composeReadTerminalSession($this->id)['state']);
        $this->assertSame('running', json_decode(file_get_contents($operation), true)['state']);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed', 1500);
        $stat = @file_get_contents("/proc/$pid/stat");
        $this->assertTrue($stat === false || str_contains($stat, ') Z '));
        $this->assertSame(143, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertSame(143, json_decode(file_get_contents($operation), true)['exitCode']);
        if (!$ignoreTerm) $this->assertFileExists($cleaned);
    }

    public static function timeoutCancellationModes(): array
    {
        return [[false], [true]];
    }

    public function testLiveSpoolIsBoundedWhileFullStackLogIsPreserved(): void
    {
        $log = $this->directory . '/last_cmd.log';
        $this->launch('head -c 3145728 /dev/zero; printf final-output', [], $log);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertSame(0, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertLessThanOrEqual(1048576, filesize($this->file . '.log'));
        $this->assertSame(3145740, filesize($log));
        $this->assertStringEndsWith('final-output', (string) file_get_contents($this->file . '.log'));
        $this->assertStringContainsString('Earlier output omitted', (string) file_get_contents($this->file . '.log'));
    }

    public function testOutputFailureCannotReportSuccessfulSession(): void
    {
        $this->launch('printf output', [], $this->directory);
        $this->waitFor(fn() => \composeReadTerminalSession($this->id)['state'] === 'completed');
        $this->assertNotSame(0, \composeReadTerminalSession($this->id)['exitCode']);
        $this->assertStringContainsString('Unable to open terminal output files', stream_get_contents($this->pipes[2]));
    }

    public function testAcceptedCommandKeepsTrackingWhenViewerCannotStart(): void
    {
        $this->assertStartupResponse(false);
    }

    public function testFailedLauncherCompletesQueuedOperationWithoutExecutingCommand(): void
    {
        $this->assertStartupResponse(true);
    }

    private function assertStartupResponse(bool $failLauncher): void
    {
        $bin = $this->directory . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/ttyd', "#!/bin/sh\nexit 1\n");
        chmod($bin . '/ttyd', 0700);
        if ($failLauncher) {
            file_put_contents($bin . '/setsid', "#!/bin/sh\nexit 1\n");
            chmod($bin . '/setsid', 0700);
        }
        $before = glob(dirname($this->file) . '/*.json');
        $code = 'define("COMPOSE_SKIP_TTYD_EXEC", false); require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
            . 'require ' . var_export(dirname(__DIR__, 2) . '/source/compose.manager/include/TerminalSession.php', true) . ';'
            . '$_POST["trackOperation"] = "1"; $operations = [];'
            . '$command = composeTrackUiCommand(["sh", "-c", ' . var_export('sleep 0.1; touch ' . escapeshellarg($this->directory . '/executed'), true) . '], "startup-test", $operations);'
            . 'composeEchoTerminalSession(implode(" ", array_map("escapeshellarg", $command)), $operations, false);';
        $process = proc_open([PHP_BINARY, '-r', $code], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, null, array_merge(getenv(), ['PATH' => $bin . ':' . getenv('PATH')]));
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $response = json_decode(stream_get_contents($pipes[1]), true);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);
        $newFiles = array_diff(glob(dirname($this->file) . '/*.json'), $before);
        foreach ($newFiles as $file) $this->operationFiles[] = $file;
        $this->assertIsArray($response);
        $operation = \composeUiOperationFile('startup-test', $response['operations']['startup-test']);
        $this->waitFor(fn() => (json_decode((string) file_get_contents($operation), true)['state'] ?? '') === 'completed');
        if ($failLauncher) {
            $this->assertSame('terminal', $response['error']);
            $this->assertSame(1, json_decode((string) file_get_contents($operation), true)['exitCode']);
            $this->assertFileDoesNotExist($this->directory . '/executed');
        } else {
            $this->assertStringContainsString('ShowTtyd.php', $response['url']);
            $this->assertArrayNotHasKey('background', $response);
            $this->assertSame(0, json_decode((string) file_get_contents($operation), true)['exitCode']);
            $this->assertFileExists($this->directory . '/executed');
        }
    }

    public function testSessionIdentifiersCannotEscapeReceiptDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \composeStopTerminalSession('../other-command');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            if (\composeReadTerminalSession($this->id)['state'] === 'running') {
                \composeStopTerminalSession($this->id);
            }
            fclose($this->pipes[1]);
            fclose($this->pipes[2]);
            proc_close($this->process);
        }
        foreach (array_merge([$this->file], $this->operationFiles) as $file) {
            @unlink($file);
            @unlink($file . '.log');
            @unlink($file . '.stderr');
            @unlink($file . '.log.generation');
            @unlink($file . '.log.viewed');
            @unlink($file . '.viewer.json');
            @unlink($file . '.viewer.lock');
            @unlink($file . '.detach-requested');
            @unlink($file . '.detach-ready');
            @unlink($file . '.detach.lock');
        }
        unset($_POST['trackOperation']);
        parent::tearDown();
    }
}
