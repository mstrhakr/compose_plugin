const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../source/compose.manager/javascript/composeIcons.js'), 'utf8');
const context = {};
vm.runInNewContext(source, context);

const local = '/mnt/user/icons/grafana icon.png';
const expected = '/plugins/compose.manager/IconCache.php?src=' + encodeURIComponent(local) + '&ct=grafana';
assert.equal(context.isValidIconSrc('file://' + local), true);
assert.equal(context.composeIconSrc('file://' + local, 'grafana'), expected);
assert.equal(context.composeIconSrc(local, 'grafana'), expected);
const configIcon = '/boot/config/plugins/compose.manager/icons/custom.png';
assert.equal(context.composeIconSrc(' file://' + configIcon + ' '), '/plugins/compose.manager/IconCache.php?src=' + encodeURIComponent(configIcon));
assert.equal(context.composeIconSrc('file:///etc/passwd'), '/plugins/compose.manager/images/question.png');
assert.equal(context.composeIconSrc('file://remote/mnt/icon.png'), '/plugins/compose.manager/images/question.png');
assert.equal(context.composeIconSrc('file://'), '/plugins/compose.manager/images/question.png');
assert.equal(context.composeIconSrc('https://example.com/icon.png'), '/plugins/compose.manager/IconCache.php?src=' + encodeURIComponent('https://example.com/icon.png'));
assert.equal(context.composeIconSrc('data:image/png;base64,abc'), 'data:image/png;base64,abc');
assert.equal(context.composeIconSrc('/plugins/example/icon.png'), '/plugins/example/icon.png');

const main = fs.readFileSync(path.join(__dirname, '../../source/compose.manager/javascript/composeManagerMain.js'), 'utf8');
for (const variable of ['url', 'iconUrl']) {
    const preview = main.match(new RegExp('if \\(' + variable + ' && isValidIconSrc\\(' + variable + '\\)\\) \\{[^]*?\\n\\s*\\} else \\{[^]*?\\n\\s*\\}'));
    assert.ok(preview, variable + ' preview handling exists');
    for (const [value, expectedSrc, visible] of [
        ['file://' + local, '/plugins/compose.manager/IconCache.php?src=' + encodeURIComponent(local), true],
        [' file://' + local + ' ', '/plugins/compose.manager/IconCache.php?src=' + encodeURIComponent(local), true],
        ['/plugins/example/icon.png', '/plugins/example/icon.png', true],
        ['/path"><img src=x onerror=alert(1)>', '/path%22%3E%3Cimg src=x onerror=alert(1)%3E', true],
        ['https://example.com/icon.png', 'https://example.com/icon.png', true],
        ['https://example.com/%3C?q=<x>&a=1', 'https://example.com/%3C?q=%3Cx%3E&a=1', true],
        ['data:image/png;base64,abc', 'data:image/png;base64,abc', true],
        ['data:image/svg+xml,<svg></svg>', 'data:image/svg+xml,%3Csvg%3E%3C/svg%3E', true],
        ['file:///etc/passwd', null, false],
        ['javascript:alert(1)', null, false],
        ['', null, false],
    ]) {
        const state = { src: null, visible: false };
        context[variable] = variable === 'url' ? value.trim() : value;
        context.document = {
            getElementById: id => {
                assert.equal(id, 'settings-icon-preview-img');
                return { setAttribute: (name, src) => { assert.equal(name, 'src'); state.src = src; } };
            },
        };
        context.$ = selector => ({
            show: () => { assert.equal(selector, '#settings-icon-preview'); state.visible = true; },
            hide: () => { assert.equal(selector, '#settings-icon-preview'); state.visible = false; },
        });
        vm.runInNewContext(preview[0], context);
        assert.deepEqual(state, { src: expectedSrc, visible }, variable + ' preview for ' + value);
    }
}
