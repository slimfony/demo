// @ts-check
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');

const shots = 'screenshots';
const number = async (locator) => Number((await locator.innerText()).replace(/[^0-9]/g, ''));

test.beforeAll(() => fs.mkdirSync(shots, { recursive: true }));

test('the page loads and shows the running system', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('heading', { level: 1 })).toContainText('PHP never left');
  await expect(page.locator('#status-text')).toHaveText('All systems normal');
  await expect(page.locator('[data-fact="php"]').first()).toContainText(/PHP 8\.6\.\d+/);
  await expect(page.locator('[data-fact="demo"]').first()).not.toHaveText('–'); // the version this build runs
  await expect(page.locator('[data-fact="server-memory"]').first()).toContainText('MiB');
  await expect(page.locator('[data-fact="server"]').first()).toContainText('worker');
});

test('a reload during an import does not lose it: the page follows the run again', async ({ page }) => {
  await page.goto('/');
  await page.locator('#run-form select[name="zips"]').selectOption('1000');
  await page.locator('#run-start').click();
  await expect(page.locator('#run-tiles .tile')).toHaveCount(1000);
  await expect.poll(() => number(page.locator('#p-uploaded')), { timeout: 30_000 }).toBeGreaterThan(0);

  // F5 while the ZIPs are uploaded and imported: the server goes on, the page joins the run again
  await page.reload();
  await expect(page.locator('#run-tiles .tile')).toHaveCount(1000);
  await expect(page.locator('#run-start')).toBeDisabled();

  await expect(page.locator('#r-title')).toContainText('Done in', { timeout: 170_000 });
  expect(await number(page.locator('#p-imported'))).toBe(1000);
  await expect(page.locator('#run-tiles .tile.queued, #run-tiles .tile.running, #run-tiles .tile.refused')).toHaveCount(0);
});

test('"Try it" is run by the server: a reload joins the run and the result shows', async ({ page }) => {
  await page.goto('/');
  await page.locator('#push-form select[name="total"]').selectOption('200000');
  await page.locator('#push-start').click();
  await expect(page.locator('#push-start')).toBeDisabled();

  await page.reload();
  await expect(page.locator('#push-start')).toBeDisabled(); // the page found the run that is still going

  await expect(page.locator('#res-done')).toHaveText('200,000', { timeout: 90_000 });
  await expect(page.locator('.toast')).toContainText('200,000 sent');
  await expect(page.locator('#res-errors')).toHaveText('0');
  await expect(page.locator('#push-start')).toBeEnabled();
});
test('an import runs from the first upload to the result', async ({ page }) => {
  await page.goto('/');
  await page.locator('#run-form select[name="zips"]').selectOption('50');
  await page.locator('#run-form select[name="faults"]').selectOption('0.03');
  await page.locator('#run-start').click();

  // the tiles appear and move
  await expect(page.locator('#run-tiles .tile')).toHaveCount(50);
  await page.locator('#import').scrollIntoViewIfNeeded();
  await page.screenshot({ path: `${shots}/import-running.png` });

  // the result is the end of the run
  await expect(page.locator('#r-title')).toContainText('Done in', { timeout: 150_000 });
  expect(await number(page.locator('#p-imported'))).toBe(50);

  // every tile ended as booked or booked with rejected statements, none is waiting, importing or refused
  const states = await page.locator('#run-tiles .tile').evaluateAll((tiles) => tiles.map((t) => ['queued', 'running', 'done', 'problems', 'failed', 'refused'].find((c) => t.classList.contains(c))));
  expect(states.filter((s) => s === 'queued' || s === 'running' || s === 'refused')).toEqual([]);

  // 50 ZIPs of 10 statements: what was booked and what was rejected adds up
  const booked = await number(page.locator('#s-booked'));
  const rejected = await number(page.locator('#s-rejected'));
  const rolledBack = await number(page.locator('#s-rolled'));
  expect(booked + rejected + rolledBack).toBe(500);
  expect(booked).toBeGreaterThan(400);

  // the tiles of the uploads that came with a token carry a shield
  expect(await page.locator('#run-tiles .tile.jwt').count()).toBeGreaterThan(40);

  await page.locator('#import').scrollIntoViewIfNeeded();
  await page.screenshot({ path: `${shots}/import-done.png`, fullPage: false });
});

test('a broken token is refused for its reason, a valid one is accepted', async ({ page }) => {
  await page.goto('/');
  const send = async (kind) => {
    await page.locator('#upload-form select[name="kind"]').selectOption(kind);
    await page.locator('#upload-start').click();
    await expect(page.locator('#upload-start')).toBeEnabled();
    return page.locator('#upload-results dd').first();
  };

  await expect(await send('valid')).toContainText('Accepted');
  await expect(await send('expired')).toContainText('token was not accepted');
  await expect(await send('missing_scope')).toContainText('no permission');
  await expect(await send('sandbox')).toContainText('Accepted');
});

test('the dark theme works and is remembered', async ({ page }) => {
  await page.goto('/');
  await page.locator('#theme-toggle').click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.screenshot({ path: `${shots}/page-dark.png` });
});

test('the live numbers and the batch list fill in', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('#batch-rows tr').first()).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('#kpi-total')).not.toHaveText('–');
});

test('choices that rule each other out are set for the visitor, with the reason', async ({ page }) => {
  await page.goto('/');
  const lock = page.locator('#run-form select[name="lock_order"]');
  await page.locator('#run-form select[name="lock_order"]').selectOption('appearance');
  await page.locator('#run-form select[name="mode"]').selectOption('strict');
  await expect(lock).toBeDisabled();
  await expect(lock).toHaveValue('sorted');
  await expect(page.locator('#run-hint')).toContainText('sorted order');

  await page.locator('#upload-form select[name="kind"]').selectOption('sandbox');
  await expect(page.locator('#upload-form select[name="mode"]')).toBeDisabled();
  await expect(page.locator('#upload-hint')).toContainText('keeps the good ones');
});

test('an import that is not accepted says so and gives the button back', async ({ page }) => {
  await page.route('**/api/import/runs', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 500, json: {} }) : route.continue()));
  await page.goto('/');
  await page.locator('#run-start').click();
  await expect(page.locator('#run-note')).toContainText('The import was not started');
  await expect(page.locator('#run-start')).toBeEnabled();
  await expect(page.locator('#r-title')).toHaveText('none yet');
});

test('a run in which every ZIP was refused is shown as failed, not as done', async ({ page }) => {
  await page.goto('/');
  await page.route('**/api/import/runs', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 202, json: {} }) : route.continue()));
  const at = Math.floor(Date.now() / 1000);
  const items = Array.from({ length: 50 }, (_, idx) => ({ idx, http_status: 401, via: 'jwt' }));
  await page.route('**/api/import/runs/latest', (route) => route.fulfill({ json: { run: { status: 'uploaded', zips: 50, created_at: at }, items, at } }));
  await page.locator('#run-form select[name="zips"]').selectOption('50');
  await page.locator('#run-start').click();

  await expect(page.locator('#run-result')).toHaveClass(/bad/, { timeout: 30_000 });
  await expect(page.locator('.toast.bad')).toContainText('every ZIP was refused');
  await expect(page.locator('#r-title')).toContainText('every ZIP was refused');
  await expect(page.locator('#r-problem')).toContainText('the token was not accepted');
  await expect(page.locator('#run-start')).toBeEnabled();
});

test('the end of an import does not move the page: a toast says it and leads to the result', async ({ page }) => {
  const at = Math.floor(Date.now() / 1000);
  let status = 'running';
  const items = () => Array.from({ length: 50 }, (_, idx) => ({ idx, http_status: 202, via: 'jwt', status, statements_ok: 10, statements_failed: 0, statements_rolled_back: 0 }));
  await page.route('**/api/import/runs/latest', (route) => route.fulfill({ json: { run: { status: 'uploaded', zips: 50, created_at: at }, items: items(), at } }));
  await page.goto('/');
  await expect(page.locator('#run-tiles .tile.running')).toHaveCount(50);
  const top = () => page.locator('#log-view').evaluate((view) => Math.round(view.getBoundingClientRect().top));
  await page.locator('#log-view').evaluate((view) => view.scrollIntoView({ behavior: 'instant', block: 'center' }));
  const before = await top();

  status = 'done';
  await expect(page.locator('.toast')).toContainText('500 statements booked', { timeout: 30_000 });
  expect(await top()).toBe(before);

  await page.locator('.toast').getByRole('button', { name: 'Show result' }).click();
  await expect(page.locator('#r-booked')).toBeInViewport();
  await expect(page.locator('#r-booked')).toHaveText('500');
});

test('the log stands still while the reader is back in it, and follows again from its end', async ({ page }) => {
  await page.goto('/');
  // lines of our own, as fast as a busy import writes them
  await page.evaluate(async () => {
    const { setupLogView } = await import('/js/activity.js');
    const push = setupLogView();
    let n = 0;
    const lines = (count) => { for (let i = 0; i < count; i += 1) push({ level: 'info', service: 'importer', message: `line ${n += 1}` }); };
    lines(200);
    setInterval(() => lines(10), 50);
  });
  const view = page.locator('#log-view');
  const fromEnd = () => view.evaluate((v) => Math.round(v.scrollHeight - v.scrollTop - v.clientHeight));
  await expect(view.locator('.log-line')).toHaveCount(150);
  expect(await fromEnd()).toBe(0);

  // up in small steps, the way a touchpad or a smooth wheel moves it
  await view.evaluate(async (v) => {
    for (let i = 0; i < 40; i += 1) {
      v.scrollTop -= 8;
      await new Promise(requestAnimationFrame);
    }
  });
  const reached = await fromEnd();
  expect(reached).toBeGreaterThan(300);
  const text = await view.innerText();
  await expect(page.locator('#log-latest')).toBeVisible();
  await page.waitForTimeout(500);
  expect(await fromEnd()).toBe(reached);
  expect(await view.innerText()).toBe(text);

  await page.locator('#log-latest').click();
  await expect(page.locator('#log-latest')).toBeHidden();
  await expect.poll(() => view.innerText()).not.toBe(text);
  expect(await fromEnd()).toBe(0);
});

test('the chaos buttons ask first, and are switched off when the server has no chaos', async ({ page }) => {
  let calls = 0;
  await page.route('**/api/chaos/**', (route) => { calls += 1; return route.fulfill({ status: 404, json: {} }); });
  await page.goto('/');
  const kill = page.locator('#chaos-kill');
  await kill.click();
  await expect(kill).toContainText('for everyone?');
  expect(calls).toBe(0);

  await kill.click();
  await expect(page.locator('.toast.bad')).toContainText('turned off');
  await expect(kill).toBeDisabled();
  await expect(page.locator('#chaos-cut')).toBeDisabled();
});

test('"Send requests" that is not accepted says so, and the empty batch list says it is empty', async ({ page }) => {
  await page.route('**/api/load/runs', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 500, json: {} }) : route.continue()));
  await page.route('**/api/batches*', (route) => route.fulfill({ json: { batches: [] } }));
  await page.goto('/');
  await page.locator('#push-start').click();
  await expect(page.locator('#push-note')).toContainText('The requests were not started');
  await expect(page.locator('#push-start')).toBeEnabled();
  await expect(page.locator('#batch-rows')).toContainText('No ZIP files yet');
});

test('a server that stops answering is announced next to the live numbers', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('#kpi-total')).not.toHaveText('–');
  await page.route('**/api/stats', (route) => route.abort());
  await expect(page.locator('#live .conn-note')).toContainText('not answering', { timeout: 15_000 });
});
