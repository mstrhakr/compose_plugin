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
