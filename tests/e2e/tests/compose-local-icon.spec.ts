import { expect, test } from '@playwright/test';

const stack = (process.env.E2E_ICON_STACK || '').trim();
const container = (process.env.E2E_ICON_CONTAINER || '').trim();
const iconPath = (process.env.E2E_ICON_PATH || '').trim();

test.skip(!process.env.E2E_BASE_URL || !stack || !container || !iconPath,
  'Set E2E_BASE_URL, E2E_ICON_STACK, E2E_ICON_CONTAINER and E2E_ICON_PATH.');

test('a deployed container displays its normalized local icon', async ({ page }) => {
  test.setTimeout(90_000);
  expect(container).toMatch(/^[A-Za-z0-9][A-Za-z0-9._-]*$/);
  expect(iconPath.startsWith('/mnt/') || iconPath.startsWith('/boot/config/plugins/compose.manager/')).toBe(true);

  await page.route('**/plugins/compose.manager/include/{Exec,ComposeUtil}.php**', async (route) => {
    const request = route.request();
    if (request.method() !== 'POST') {
      await route.continue();
      return;
    }
    const params = new URLSearchParams(request.postData() || '');
    if (request.url().includes('/Exec.php') &&
        params.get('action') === 'getStackContainers' && params.get('script') === stack) {
      await route.continue();
    } else {
      await route.abort('blockedbyclient');
    }
  });

  await page.goto(process.env.E2E_COMPOSE_PATH || '/Docker/Compose', { waitUntil: 'domcontentloaded' });
  const exactRow = page.locator(`#compose_list tr.compose-sortable[data-project=${JSON.stringify(stack)}]`);
  await expect(exactRow).toHaveCount(1, { timeout: 30_000 });
  const rowId = await exactRow.getAttribute('id');
  if (!rowId || !rowId.startsWith('stack-row-')) throw new Error('Target stack row has no valid ID');
  const stackId = rowId.slice('stack-row-'.length);
  const iconResponse = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.pathname === '/plugins/compose.manager/IconCache.php' &&
      url.searchParams.get('src') === iconPath && url.searchParams.get('ct') === container;
  }, { timeout: 30_000 });
  await exactRow.click();

  const details = page.locator(`[id=${JSON.stringify('details-row-' + stackId)}]`);
  const image = details.locator(`tr[data-container=${JSON.stringify(container)}] td.ct-name img`);
  await expect(image).toBeVisible({ timeout: 30_000 });
  await expect.poll(async () => page.evaluate(({ stackId, container }) => {
    const cache: Record<string, Array<{ name: string; icon: string }>> | undefined =
      Reflect.get(window, 'stackContainersCache');
    return cache?.[stackId]?.find((item) => item.name === container)?.icon;
  }, { stackId, container })).toBe('file://' + iconPath);

  const response = await iconResponse;
  expect(response.status(), 'Icon cache must serve the image, not redirect to the fallback').toBe(200);
  expect(response.headers()['content-type']).toContain('image/png');
  await expect.poll(async () => image.evaluate((img: HTMLImageElement) => {
    const url = new URL(img.currentSrc);
    return {
      path: url.pathname,
      source: url.searchParams.get('src'),
      container: url.searchParams.get('ct'),
      loaded: img.complete && img.naturalWidth > 0,
    };
  })).toEqual({
    path: '/plugins/compose.manager/IconCache.php',
    source: iconPath,
    container,
    loaded: true,
  });
});
