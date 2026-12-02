import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const source = readFileSync(resolve(__dirname, '../../../source/compose.manager/javascript/composeEditorSources.js'), 'utf8');
const main = readFileSync(resolve(__dirname, '../../../source/compose.manager/javascript/composeManagerMain.js'), 'utf8');
const parseSave = main.match(/^function parseSaveResponse\([^]*?\n\}/m)![0];
const loadFiles = main.match(/^function loadEditorFiles\([^]*?\n\}/m)![0];
const iconSanitizer = main.match(/^function sanitizeIconPreviewSrc\([^]*?\n\}/m)![0];
const iconHelpers = readFileSync(resolve(__dirname, '../../../source/compose.manager/javascript/composeIcons.js'), 'utf8');
const iconPreview = main.match(/\$input\.data\('iconDebounce', setTimeout\(function\(\) \{([^]*?)\n\s*\}, 300\)\);/)![1];
const settingsPreviews = ['url', 'iconUrl'].map(variable => {
  const match = main.match(new RegExp('if \\(' + variable + ' && isValidIconSrc\\(' + variable + '\\)\\) \\{[^]*?\\n\\s*\\} else \\{[^]*?\\n\\s*\\}'));
  if (!match) throw new Error('Missing settings icon preview handler: ' + variable);
  return { variable, code: match[0] };
});
interface Harness extends Window {
  postEditorSourceSave(payload: Record<string, string | undefined>): { done(fn: (body: string) => void): void };
  loadEditorSharedSources(project: string): void;
  loadEditorFiles(project: string): void;
  requests: { data: Record<string, string>; deferred: { resolve(data: string): void; reject(): void } }[];
  prompts: { options: { text: string }; callback: (accepted: boolean) => void }[];
  result: string;
  values: Record<string, unknown>;
  editorModal: { currentProject: string; sourceRevisions: Record<string, string> };
  parseSaveResponse(data: string, errors: string[], target: string): boolean;
}
test.use({ storageState: { cookies: [], origins: [] } });
test.beforeEach(async ({ page }) => {
  await page.addScriptTag({ content: `
    var requests = [], prompts = [], values = {}, result = '', caURL = '/exec';
    var editorModal = { currentProject: 'a', sourceRevisions: { '/source': 'loaded' } };
    function composeEscapeHtml(text) { return text.replace(/&/g, '&amp;').replace(/</g, '&lt;'); }
    function swal(options, callback) { prompts.push({options, callback}); }
    function handleStaleEditorResponse() { throw new Error('Content conflicts must not reload the editor'); }
    swal.close = function() {};
    function $(selector) { return {
      hide() {values[selector + ':visible'] = false; return this;},
      text(value) {values[selector + ':text'] = value; return this;},
      toggle(value) {values[selector + ':visible'] = value; return this;},
      prop(name, value) {if (value === undefined) return values[selector + ':' + name]; values[selector + ':' + name] = value; return this;}
    }; }
    $.Deferred = function() {
      var done = [], fail = [], state = '', value;
      var promise = {
        done(fn) {done.push(fn); if(state === 'done')fn(value); return this;},
        then(fn) {return this.done(fn);},
        fail(fn) {fail.push(fn); if(state === 'fail')fn(); return this;},
        always(fn) {this.done(fn); this.fail(fn); return this;}
      };
      return {resolve(data) {state='done'; value=data; done.forEach(fn=>fn(data));},
        reject() {state='fail'; fail.forEach(fn=>fn());}, promise() {return promise;}};
    };
    $.post = function(url, data) {var deferred=$.Deferred(); requests.push({data: {...data},deferred}); return deferred.promise();};
    var jQuery = $;
    jQuery.parseJSON = JSON.parse;
    $.when = function() {return $.Deferred().promise();};
    ${source}
    ${parseSave}
    ${loadFiles}
  ` });
});

test('shared confirmation preserves edits on cancel and escapes file and stack names', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.postEditorSourceSave({ action: 'saveYml', script: 'a', expectedPath: '/source', scriptContents: 'keep edits' }).done(body => { w.result = body; });
    w.requests[0].deferred.resolve(JSON.stringify({ errorCode: 'shared_source_confirmation', confirmation: 'token',
      shared: [{ path: '<file>', stacks: ['<stack>'] }], incomplete: [] }));
    const text = w.prompts[0].options.text;
    w.prompts[0].callback(false);
    return { text, result: w.result, count: w.requests.length };
  });
  expect(state.text).toContain('&lt;file>');
  expect(state.text).not.toContain('<stack>');
  expect(JSON.parse(state.result).result).toBe('error');
  expect(state.count).toBe(1);
});

test('accepted save retries with exact server confirmation and retained content', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.postEditorSourceSave({ action: 'saveEnv', script: 'a', expectedPath: '/source', scriptContents: 'SECRET=not logged' }).done(body => { w.result = body; });
    w.requests[0].deferred.resolve(JSON.stringify({ errorCode: 'shared_source_confirmation', confirmation: 'token', shared: [], incomplete: [] }));
    w.prompts[0].callback(true);
    const retry = w.requests[1].data;
    w.requests[1].deferred.resolve('/source saved');
    return { retry, result: w.result };
  });
  expect(state.retry.sharedConfirmation).toBe('token');
  expect(state.retry.expectedRevision).toBe('loaded');
  expect(state.retry.scriptContents).toBe('SECRET=not logged');
  expect(state.result).toBe('/source saved');
});

test('dismissed opening notice is quiet but exposes a reversible preference', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.loadEditorSharedSources('a');
    w.requests[0].deferred.resolve(JSON.stringify({ result: 'success', dismissed: true, shared: [], incomplete: [] }));
    return { values: w.values, prompts: w.prompts.length };
  });
  expect(state.values['#editor-shared-sources-message:visible']).toBe(false);
  expect(state.values['#editor-shared-sources:visible']).toBe(true);
  expect(state.values['#editor-shared-sources-dismissed:checked']).toBe(true);
  expect(state.prompts).toBe(0);
});

test('older sharing response cannot replace a newer opening notice', async ({ page }) => {
  const values = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.loadEditorSharedSources('a'); w.loadEditorSharedSources('a');
    w.requests[1].deferred.resolve(JSON.stringify({ result: 'success', dismissed: true, shared: [], incomplete: [] }));
    w.requests[0].deferred.resolve(JSON.stringify({ result: 'success', dismissed: false, shared: [{path:'old', stacks:['b']}], incomplete: [] }));
    return w.values;
  });
  expect(values['#editor-shared-sources-dismissed:checked']).toBe(true);
});

test('content conflicts retain the loaded revision and warn without reloading or retrying', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    const errors: string[] = [];
    let accepted = true;
    w.postEditorSourceSave({ action: 'saveYml', script: 'a', expectedPath: '/source', scriptContents: 'unsaved edits' })
      .done(body => { accepted = w.parseSaveResponse(body, errors, 'compose file'); });
    const payload = w.requests[0].data;
    w.requests[0].deferred.resolve(JSON.stringify({ result: 'error', errorCode: 'stale_content', message: 'Copy your edits before reloading.' }));
    return { accepted, errors, count: w.requests.length, payload, revision: w.editorModal.sourceRevisions['/source'], prompts: w.prompts.length };
  });
  expect(state.accepted).toBe(false);
  expect(state.errors).toEqual(['Copy your edits before reloading.']);
  expect(state.payload.expectedRevision).toBe('loaded');
  expect(state.payload.scriptContents).toBe('unsaved edits');
  expect(state.revision).toBe('loaded');
  expect(state.count).toBe(1);
  expect(state.prompts).toBe(1);
});

test('missing loaded revision refuses to send a potentially destructive save', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.postEditorSourceSave({ action: 'saveOverride', script: 'a', expectedPath: '/unloaded' }).done(body => { w.result = body; });
    return { result: w.result, count: w.requests.length };
  });
  expect(JSON.parse(state.result).message).toContain('Copy your edits');
  expect(state.count).toBe(0);
});

test('missing Labels model revisions cannot fall back to a newer raw editor revision', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.postEditorSourceSave({ action: 'saveOverride', script: 'a', expectedPath: '/source', expectedRevision: undefined })
      .done(body => { w.result = body; });
    return { result: w.result, count: w.requests.length };
  });
  expect(JSON.parse(state.result).result).toBe('error');
  expect(state.count).toBe(0);
});

test('Labels saves require the main Compose revision as well as the override revision', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.postEditorSourceSave({ action: 'saveOverride', script: 'a', expectedPath: '/source',
      expectedRevision: 'override-model', expectedComposeRevision: undefined }).done(body => { w.result = body; });
    return { result: w.result, count: w.requests.length };
  });
  expect(JSON.parse(state.result).result).toBe('error');
  expect(state.count).toBe(0);
});

test('failed source reads show errors and do not hydrate save revisions', async ({ page }) => {
  const state = await page.evaluate(() => {
    const w = window as typeof window & Harness;
    w.loadEditorFiles('a');
    w.requests[0].deferred.resolve(JSON.stringify({ result: 'error', message: 'Compose file is unreadable.' }));
    w.requests[1].deferred.resolve(JSON.stringify({ result: 'error', message: 'Environment file is unreadable.' }));
    return { messages: w.prompts.map(prompt => prompt.options.text), revisions: w.editorModal.sourceRevisions };
  });
  expect(state.messages).toEqual(['Compose file is unreadable.', 'Environment file is unreadable.']);
  expect(state.revisions).toEqual({ '/source': 'loaded' });
});

test('icon preview uses exact service IDs and never retargets another element', async ({ page }) => {
  await page.route('**/*', route => route.abort());
  await page.addScriptTag({ content: iconHelpers + '\n' + iconSanitizer });
  const result = await page.evaluate(({ callback }) => {
    const update = new Function('$input', callback);
    const cases = ['foo.bar', '123', 'web, #other-frame'];
    const iframe = document.createElement('iframe');
    iframe.id = 'other-frame';
    document.body.appendChild(iframe);
    const sources = cases.map(service => {
      const image = document.createElement('img');
      image.id = 'label-icon-preview-' + service;
      const input = document.createElement('input');
      input.setAttribute('data-service', service);
      document.body.appendChild(image);
      update({ 0: input, val: () => '/plugins/compose.manager/images/question.png' });
      return image.getAttribute('src');
    });
    const nonImage = document.createElement('div');
    nonImage.id = 'label-icon-preview-not-image';
    document.body.appendChild(nonImage);
    const input = document.createElement('input');
    input.setAttribute('data-service', 'not-image');
    update({ 0: input, val: () => '/ignored.png' });
    input.setAttribute('data-service', 'missing');
    update({ 0: input, val: () => '/ignored.png' });
    input.setAttribute('data-service', 'foo.bar');
    update({ 0: input, val: () => 'javascript:alert(1)' });
    return { sources, iframeSource: iframe.getAttribute('src'), nonImageSource: nonImage.getAttribute('src'),
      rejectedSource: document.getElementById('label-icon-preview-foo.bar')?.getAttribute('src') };
  }, { callback: iconPreview });
  expect(result.sources).toEqual(Array(3).fill('/plugins/compose.manager/images/question.png'));
  expect(result.iframeSource).toBeNull();
  expect(result.nonImageSource).toBeNull();
  expect(result.rejectedSource).toBe('/plugins/compose.manager/images/question.png');
});

test('settings icon previews treat HTML-like input as an image attribute', async ({ page }) => {
  await page.route('**/*', route => route.abort());
  await page.setContent('<base href="https://example.test/"><div id="settings-icon-preview"><img id="settings-icon-preview-img"></div>');
  await page.addScriptTag({ content: iconHelpers });
  const results = await page.evaluate(async ({ previews }) => {
    const preview = document.getElementById('settings-icon-preview')!;
    const image = document.getElementById('settings-icon-preview-img')!;
    const dollar = () => ({
      show: () => { preview.style.display = ''; },
      hide: () => { preview.style.display = 'none'; },
    });
    const sources = ['/path"><img src=x onerror=alert(1)>', 'https://example.test/%3C?q=<x>&a=1', 'data:image/svg+xml,<svg></svg>'];
    return Promise.all(previews.flatMap(({ variable, code }) => {
      const update = new Function('$', variable, code);
      return sources.map(async source => {
        update(dollar, source);
        const resolved = (image as HTMLImageElement).src;
        return {
          resolved: source.startsWith('data:') ? await (await fetch(resolved)).text() : resolved,
          expected: source.startsWith('data:') ? await (await fetch(source)).text() : new URL(source, document.baseURI).href,
          images: document.querySelectorAll('img').length,
        };
      });
    }));
  }, { previews: settingsPreviews });
  for (const result of results) {
    expect(result.resolved).toBe(result.expected);
    expect(result.images).toBe(1);
  }
});
