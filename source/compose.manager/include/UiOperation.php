<?php

require_once __DIR__ . '/Defines.php';

function composeUiOperationFile(string $project, string $id): string
{
    if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
        throw new InvalidArgumentException('Invalid operation identifier.');
    }
    return rtrim(COMPOSE_UI_OPERATION_DIR, '/') . '/' . hash('sha256', $project) . '-' . $id . '.json';
}

/**
 * The folder for receipts, made if missing. One that is a symlink, belongs to another
 * user or is open to others is refused: they could read or swap the files in it.
 */
function composePrepareUiOperationDirectory(): string
{
    $directory = rtrim(COMPOSE_UI_OPERATION_DIR, '/');
    if (!file_exists($directory) && !is_link($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException("Could not create $directory, so the command was not started.");
    }
    clearstatcache(true, $directory);
    if (is_link($directory) || !is_dir($directory)) {
        throw new RuntimeException("$directory is not a plain folder, so the command was not started. Remove it and try again.");
    }
    $owner = fileowner($directory);
    if ($owner !== (function_exists('posix_geteuid') ? posix_geteuid() : 0)) {
        throw new RuntimeException("$directory belongs to another user (ID $owner), so the command was not started. "
            . 'Remove it and try again. If this comes back, look for a container that maps ' . dirname($directory)
            . ' and changes the owner of what is in it.');
    }
    if ((fileperms($directory) & 0077) !== 0) {
        throw new RuntimeException("$directory is open to other users, so the command was not started. Remove it and try again.");
    }
    return $directory;
}

/**
 * Why a tracked command cannot start, or null. Asked before anything is dispatched, so
 * the browser gets the reason instead of a failed request.
 */
function composeUiOperationProblem(): ?string
{
    if (($_POST['trackOperation'] ?? '') !== '1') {
        return null;
    }
    try {
        composePrepareUiOperationDirectory();
    } catch (RuntimeException $error) {
        return $error->getMessage();
    }
    return null;
}

function composeCreateUiOperation(string $project): string
{
    $id = bin2hex(random_bytes(16));
    $file = composeUiOperationFile($project, $id);
    $directory = composePrepareUiOperationDirectory();
    composeExpireUiOperations($directory);
    if (file_put_contents($file, '{"state":"queued"}', LOCK_EX) === false) {
        throw new RuntimeException('Unable to queue operation receipt.');
    }
    return $id;
}

function composeExpireUiOperations(string $directory): void
{
    $lock = fopen($directory . '/.housekeeping', 'c+');
    if ($lock === false) throw new RuntimeException('Unable to open operation housekeeping lock.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return;
        $lastRun = (int) stream_get_contents($lock);
        if ($lastRun > time() - 60) return;
        // Once per minute across requests, not once per stack in a bulk dispatch.
        $files = glob($directory . '/*.json');
        if ($files === false) throw new RuntimeException('Unable to enumerate operation receipts.');
        foreach ($files as $file) {
            if (preg_match('/^[a-f0-9]{64}-[a-f0-9]{32}\.json$/D', basename($file)) !== 1) continue;
            $stream = @fopen($file, 'rb');
            if ($stream === false) {
                clearstatcache(true, $file);
                if (!file_exists($file) && !is_link($file)) continue;
                throw new RuntimeException('Unable to inspect operation receipt.');
            }
            try {
                // Read bytes and age from the same inode while publishers atomically replace receipts.
                $contents = stream_get_contents($stream);
                $stat = fstat($stream);
                if ($contents === false || $stat === false) {
                    throw new RuntimeException('Unable to inspect operation receipt.');
                }
                $modified = $stat['mtime'];
            } finally {
                fclose($stream);
            }
            $receipt = json_decode($contents, true);
            if (in_array($receipt['state'] ?? '', ['queued', 'running'], true)) continue;
            if ($modified < time() - 3600) {
                foreach (['.log', '.stderr', '.log.generation', '.log.viewed', '.log.connected', '.viewer.json', '.viewer.lock',
                    '.detach-requested', '.detach-ready', '.detach.lock', '.input'] as $suffix) {
                    composeExpireUiOperationFile($file . $suffix, 'Unable to expire terminal output.');
                }
            }
            if ($modified < time() - 86400) {
                composeExpireUiOperationFile($file, 'Unable to expire operation receipt.');
            }
        }
        if (!ftruncate($lock, 0) || fseek($lock, 0) !== 0 || fwrite($lock, (string) time()) === false) {
            throw new RuntimeException('Unable to record operation housekeeping.');
        }
    } finally {
        fclose($lock);
    }
}

function composeExpireUiOperationFile(string $file, string $message): void
{
    clearstatcache(true, $file);
    if (!file_exists($file) && !is_link($file)) return;
    if (@unlink($file)) return;
    clearstatcache(true, $file);
    if (file_exists($file) || is_link($file)) throw new RuntimeException($message);
}

function composeFailQueuedUiOperation(string $file): void
{
    $receipt = json_decode((string) file_get_contents($file), true);
    if (($receipt['state'] ?? '') !== 'queued') return;
    $temporary = $file . '.failed-' . getmypid();
    if (file_put_contents($temporary, '{"state":"completed","exitCode":1}') === false || !rename($temporary, $file)) {
        throw new RuntimeException('Unable to record dispatch failure.');
    }
}

/**
 * @param string[] $command
 * @param array<string, string> $operations
 * @return string[]
 */
function composeTrackUiCommand(array $command, string $project, array &$operations): array
{
    if (($_POST['trackOperation'] ?? '') !== '1') {
        return $command;
    }
    $id = composeCreateUiOperation($project);
    $file = composeUiOperationFile($project, $id);
    $operations[$project] = $id;
    return array_merge(['sh', __DIR__ . '/../scripts/compose_ui_operation.sh', $file], $command);
}
