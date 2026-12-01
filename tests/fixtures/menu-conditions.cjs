const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const root = path.join(__dirname, '../../source/compose.manager');
const cases = [
    ['Compose.page', 'show'],
    ['compose.manager.page', 'hide'],
    ['compose.manager.docker-filter.page', null],
];
for (const [file, requiredMode] of cases) {
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    const match = source.match(/^Cond="(.*)"$/m);
    assert.ok(match, file + ' has a condition');
    const condition = match[1].replace(/\\"/g, '"');
    assert.ok(!condition.includes('rc.docker status'), file + ' must not execute a Docker status probe');
    assert.ok(condition.includes("is_file('/var/run/dockerd.pid')"), file + ' must use the native Docker PID check');
    for (const arrayStarted of [false, true]) {
        for (const dockerRunning of [false, true]) {
            for (const headerMode of ['show', 'hide']) {
                const expression = condition
                    .replace("is_file('/var/run/dockerd.pid')", dockerRunning ? 'true' : 'false')
                    .replace(/exec\('\/usr\/local\/emhttp\/plugins\/compose\.manager\/scripts\/header_menu_visibility\.sh (show|hide)'\)/g,
                        (_, mode) => mode === headerMode ? 'true' : 'false');
                assert.ok(!expression.includes('exec('), file + ' must not execute host commands in this fixture');
                const php = '$var = ["fsState" => "' + (arrayStarted ? 'Started' : 'Stopped') + '"]; echo (' + expression + ') ? "1" : "0";';
                const result = spawnSync('php', ['-r', php], { encoding: 'utf8' });
                assert.equal(result.status, 0, result.stderr);
                assert.equal(result.stdout, arrayStarted && dockerRunning && (!requiredMode || requiredMode === headerMode) ? '1' : '0', file);
            }
        }
    }
}
