import { expect, test } from '@playwright/test';
import { createHash } from 'node:crypto';

test('installable scanner shell restores an encrypted queue after an offline reload', async ({ page, context }) => {
  const token = `v1.synthetic-qr.${'a'.repeat(64)}`;
  const hash = createHash('sha256').update(token).digest('hex');
  const now = Math.floor(Date.now()/1000);
  let synced = 0;
  await page.route('**/api/events/42/offline-checkin', async route => {
    if (route.request().method() === 'GET') {
      await route.fulfill({ json: { fingerprints:[hash], expires:now+1800, reconcile_until:now+28800, grant:'test-grant' } });
      return;
    }
    const { scans, grant } = route.request().postDataJSON();
    expect(grant).toBe('test-grant');
    expect(scans).toHaveLength(1);
    expect(scans[0].token).toBe(token);
    synced++;
    await route.fulfill({json:{receipts:[{id:scans[0].id,result:'valid'}]}});
  });
  await page.goto('/scanner/index.html?event=42');
  await expect(page.getByText('Offline app ready.')).toBeVisible();
  await expect.poll(() => page.evaluate(() => Boolean(navigator.serviceWorker.controller))).toBe(true);
  const password = 'offline fixture passphrase';
  await page.getByLabel('Offline passphrase').fill(password);
  await page.getByRole('button', { name:'Prepare online' }).click();
  await expect(page.getByText('Event 42 · 0 queued')).toBeVisible();
  await context.setOffline(true);
  await page.getByLabel('Ticket code').fill(token);
  await page.getByRole('button', { name:'Check offline' }).click();
  await expect(page.getByText('Event 42 · 1 queued')).toBeVisible();
  const storage = await page.evaluate(() => localStorage.getItem('unipass-scanner-encrypted-v1'));
  expect(storage).not.toContain(token);
  expect(storage).not.toContain(password);
  expect(storage).not.toContain('test-grant');
  await page.getByLabel('Language',{exact:true}).selectOption('sw');
  await expect(page.getByText('Tiketi inalingana kwa muda.')).toBeVisible();
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('lang','sw');
  await expect(page.getByRole('heading',{name:'Kichanganuzi cha Tiketi cha UniPass'})).toBeVisible();
  await page.getByLabel('Kauli ya siri ya skani').fill('wrong passphrase for test');
  await page.getByRole('button', { name:'Rejesha skani zilizohifadhiwa' }).click();
  await expect(page.getByText('Kauli ya siri si sahihi')).toBeVisible();
  await page.getByLabel('Kauli ya siri ya skani').fill(password);
  await page.getByRole('button', { name:'Rejesha skani zilizohifadhiwa' }).click();
  await expect(page.getByText('Tukio 42 · Skani 1 zinasubiri kutumwa')).toBeVisible();
  await context.setOffline(false);
  await page.getByRole('button', { name:'Tuma skani zilizohifadhiwa' }).click();
  await expect(page.getByText('Seva imekubali skani 1 kati ya 1.')).toBeVisible();
  await page.getByLabel('Lugha',{exact:true}).selectOption('en');
  await expect(page.getByText('Server accepted 1 of 1.')).toBeVisible();
  expect(synced).toBe(1);
});
