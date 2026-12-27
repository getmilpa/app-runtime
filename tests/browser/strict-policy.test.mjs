/**
 * Run with Playwright and Chromium available: node --test tests/browser/strict-policy.test.mjs
 * Every page of this package in a real browser, behind the policy of greenhouse decisions/0675 and real plugins: a
 * violation, a console line or a page error fails the test it is in.
 *
 * ALPINE names another build of Alpine to serve. The CSP build evaluates nothing, so the policy carries no exception;
 * the standard one needs 'unsafe-eval', and gets it only here.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency · Apache-2.0
 */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('playwright');
const here = (path) => fileURLToPath(new URL(path, import.meta.url));
const ALPINE = process.env.ALPINE || here('../../vendor/milpa/live-web/resources/vendor/alpine.min.js');
const evaluates = !readFileSync(ALPINE, 'utf8').includes('CSP-friendly build');
const POLICY = `default-src 'self'; script-src 'self'${evaluates ? " 'unsafe-eval'" : ''}; style-src 'self'; object-src 'none'; base-uri 'self'`;

let browser; let server; let origin;
const root = mkdtempSync(join(tmpdir(), 'milpa-strict-browser-'));

before(async () => {
  const port = await new Promise((done) => { const s = createServer().listen(0, 'localhost', () => { const { port } = s.address(); s.close(() => done(port)); }); });
  origin = `http://localhost:${port}`;
  server = spawn('php', ['-S', `localhost:${port}`, here('house.php')], {
    env: { ...process.env, HOUSE_ROOT: root, HOUSE_CSP: POLICY, HOUSE_ALPINE: process.env.ALPINE || '' }, stdio: 'ignore',
  });
  for (let i = 0; ; i++) {
    try { await fetch(origin + '/board'); break; } catch (e) { if (i > 100 || server.exitCode !== null) { throw e; } await new Promise((r) => setTimeout(r, 50)); }
  }
  browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });
});
after(async () => { await browser?.close(); server?.kill(); rmSync(root, { recursive: true, force: true }); });

// Chromium's own advice about these pages, which no policy changes.
const ADVICE = [/Password field is not contained in a form/, /pubKeyCredParams is missing/];

async function open(t, path, expected = []) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  const faults = [];
  await page.exposeFunction('violated', (what) => { faults.push('violation: ' + what); });
  await page.addInitScript(() => document.addEventListener('securitypolicyviolation', (e) => window.violated(`${e.effectiveDirective} ${e.blockedURI}`)));
  page.on('console', (m) => { if (!ADVICE.some((known) => known.test(m.text()))) { faults.push(`${m.type()}: ${m.text()}`); } });
  page.on('pageerror', (e) => faults.push('error: ' + e.message));
  t.after(async () => { await context.close(); assert.deepEqual(faults, expected); });
  const response = await page.goto(origin + path, { waitUntil: 'networkidle' });
  assert.equal(response.headers()['content-security-policy'], POLICY);
  const style = (selector, name) => page.locator(selector).first().evaluate((el, name) => getComputedStyle(el)[name], name);
  return { page, faults, style, status: response.status() };
}

const settled = (page) => page.waitForFunction(() => [...document.querySelectorAll('[x-data]')].every((el) => !Alpine.$data(el).busy));

test(`the browser enforces ${POLICY}`, async (t) => {
  const { page, faults } = await open(t, '/board?session=s1');
  await page.evaluate(() => { const s = document.createElement('script'); s.textContent = 'window.ran = true'; document.head.append(s); document.body.setAttribute('style', 'color:red'); });
  await page.waitForTimeout(50);
  assert.equal(await page.evaluate(() => window.ran), undefined);
  assert.equal(faults.filter((f) => f.startsWith('violation')).length, 2, faults.join('\n'));
  faults.length = 0;
});

test('a live page wears its theme and its table sorts over the wire', async (t) => {
  const { page, style } = await open(t, '/live/page?component=stack');
  assert.equal(await style('body', 'marginTop'), '0px', 'live-page.css');
  assert.notEqual(await style('[data-milpa-component=brand-mark]', 'display'), 'inline', "the component's own sheet");
  assert.notEqual(await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--accent')), '');
  const heading = page.locator('th[data-milpa-column=n]');
  await heading.locator('button').click();
  await page.waitForFunction(() => document.querySelector('th[data-milpa-column=n]').getAttribute('aria-sort') === 'ascending');
  await settled(page);
});

test('a proposal is written, read, activated and undone by clicking', async (t) => {
  const { page, style } = await open(t, '/live/review');
  const sent = [];
  page.on('request', (r) => { if (r.method() === 'POST') { sent.push(JSON.parse(r.postData())); } });
  const done = async (act) => { const [answer] = await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST'), act()]); assert.equal(answer.status(), 200); await settled(page); };
  assert.equal(await style('.review-grid', 'display'), 'grid', "the review's own sheet");

  await done(() => page.locator('header button').click());
  assert.equal(await page.locator('main').getAttribute('lang'), 'es');
  await done(() => page.locator('header button').click());
  assert.equal(await page.locator('main').getAttribute('lang'), 'en');

  for (const value of [10, 20]) {
    await page.locator('#review-name').fill('home');
    await page.locator('#review-type').fill('progress');
    await page.locator('#review-props').fill(JSON.stringify({ value, label: 'Harvest' }));
    await done(() => page.locator('[data-create-revision] button[type=submit]').click());
    assert.equal(await page.locator('[data-notice]').getAttribute('data-notice'), 'draft_saved');
  }
  assert.equal(await page.locator('[data-revision]').count(), 2);
  const other = page.locator('[data-revision][aria-pressed=false]');
  const id = await other.getAttribute('data-revision');
  await done(() => other.click());
  assert.equal(await page.locator('[data-selected-revision]').textContent(), id);

  const promote = page.locator('[data-review-action=promote]'); const rollback = page.locator('[data-review-action=rollback]');
  assert.deepEqual([await promote.isDisabled(), await rollback.isDisabled()], [false, true], 'nothing to undo yet');
  await done(() => promote.click());
  assert.deepEqual([await promote.isDisabled(), await rollback.isDisabled()], [true, false]);
  await done(() => rollback.click());
  assert.deepEqual([await promote.isDisabled(), await rollback.isDisabled()], [false, true]);

  assert.deepEqual(sent.map((s) => s.action), ['read', 'read', 'draft', 'draft', 'read', 'promote', 'rollback']);
  assert.deepEqual(sent.at(-1).payload, { revision: id });
  await page.frameLocator('[data-draft-preview]').locator('[role=progressbar]').waitFor();
});

test('the screen the composition skill teaches acts by clicking', async (t) => {
  const { page } = await open(t, '/live/page?component=reading-session');
  const done = async (act) => { await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST'), act()]); await settled(page); };
  await done(() => page.locator('.reading-actions button').first().click());
  assert.match(await page.locator('.reading-total').textContent(), /^1 \/ 20 /);
  await page.locator('input[name=goal]').fill('7');
  await done(() => page.locator('form button').click());
  assert.match(await page.locator('.reading-total').textContent(), /^1 \/ 7 /);
  await done(() => page.locator('header button').click());
  assert.equal(await page.locator('main').getAttribute('lang'), 'es');
  await done(() => page.locator('.reading-actions button').last().click());
  assert.match(await page.locator('.reading-total').textContent(), /^0 \/ 7 /);
});

test('the board paints the fold, wears the design system and answers', async (t) => {
  const { page, style } = await open(t, '/board?session=s1');
  await page.locator('#milpa-board .milpa-board-waiting').waitFor();
  assert.equal(await page.locator('#milpa-board-status').textContent(), 'no live push wired — this view repaints only on reload');
  assert.equal(await page.evaluate(() => typeof MilpaBoard.paintActivity), 'function');
  assert.notEqual(await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--space-4')), '', 'the tokens');
  assert.notEqual(await style('#milpa-answer-yes', 'paddingLeft'), await page.evaluate(() => { const b = document.body.appendChild(document.createElement('button')); const p = getComputedStyle(b).paddingLeft; b.remove(); return p; }), 'mui-btn is styled');
  const yes = page.locator('#milpa-answer-yes');
  assert.equal(await yes.isDisabled(), true);
  await page.locator('#milpa-answer-token').fill('a-token');
  await yes.click();
  await page.waitForFunction(() => document.getElementById('milpa-answer').hidden);
  assert.equal(await page.locator('#milpa-answer-status').textContent(), 'answered: yes');
});

test('a passkey enrolls, signs in, meets the door and approves one operation', async (t) => {
  const { page } = await open(t, '/webauthn/enroll', ['error: Failed to load resource: the server responded with a status of 403 (Forbidden)']);
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  await cdp.send('WebAuthn.addVirtualAuthenticator', { options: { protocol: 'ctap2', transport: 'usb', hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
  const [registered] = await Promise.all([page.waitForResponse('**/webauthn/register'), page.locator('button').click()]);
  const { credentialId } = await registered.json();
  await page.getByText('Registered.', { exact: false }).waitFor();
  const enroll = (scopes) => page.evaluate((said) => fetch('/test/enroll', { method: 'POST', body: JSON.stringify(said) }), { credentialId, scopes });

  await enroll(['agent:read']);
  await page.goto(origin + '/webauthn/signin?next=/milpa/admin', { waitUntil: 'networkidle' });
  await Promise.all([page.waitForURL('**/milpa/admin'), page.locator('button').click()]);
  assert.equal(await page.locator('.badge').evaluate((el) => getComputedStyle(el).borderTopStyle), 'solid', 'the refusal is styled');

  await enroll(['milpa.admin']);
  await page.goto(origin + '/webauthn/intent?operation=capabilities.enable&arguments=%7B%22capability%22%3A%22sql%22%7D', { waitUntil: 'networkidle' });
  assert.equal(await page.locator('#op').textContent(), 'capabilities.enable {"capability":"sql"}');
  await page.locator('#go').click();
  await page.waitForFunction(() => document.getElementById('out').textContent !== '');
  assert.equal(await page.locator('#out').textContent(), 'Authorized: capabilities.enable');
  assert.match(await page.locator('#out').getAttribute('class'), /ok/);
});
