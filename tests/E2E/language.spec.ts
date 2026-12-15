import {expect,test} from '@playwright/test';

test('Kiswahili applies on public and portal routes and survives a reload',async ({page})=>{
  await page.goto('/');
  await expect(page.getByRole('heading',{name:'Upcoming events'})).toBeVisible();
  await page.getByLabel('Language',{exact:true}).selectOption('sw');
  await expect(page.locator('html')).toHaveAttribute('lang','sw');
  await expect(page.getByRole('heading',{name:'Matukio yajayo'})).toBeVisible();
  await expect(page.getByText(/Jumla ya majaribio:/).first()).toBeVisible();
  await page.getByRole('link',{name:'Ingia',exact:true}).click();
  await expect(page.getByRole('heading',{name:'Ingia',exact:true})).toBeVisible();
  await page.getByLabel('Barua pepe').fill('demo@unipass.test');
  await page.getByLabel('Nenosiri',{exact:true}).fill('ChangeMe123!');
  await page.getByRole('button',{name:'Ingia',exact:true}).click();
  await expect(page.getByRole('heading',{name:/^Karibu,/})).toBeVisible();
  await page.goto('/wallet');
  await expect(page.getByRole('heading',{name:'Mkoba wa tiketi'})).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading',{name:'Mkoba wa tiketi'})).toBeVisible();
  await page.getByLabel('Lugha',{exact:true}).selectOption('en');
  await expect(page.getByRole('heading',{name:'Ticket wallet'})).toBeVisible();
  await expect(page.locator('html')).toHaveAttribute('lang','en');
});

test('Kiswahili carries into staff access and reporting without changing form values', async ({browser}) => {
  const baseURL = process.env.UNIPASS_E2E_URL ?? 'http://127.0.0.1:8000';
  for (const role of ['administrator','finance']) {
    const context = await browser.newContext({baseURL});
    try {
      const page = await context.newPage();
      await page.goto('/login');
      await page.getByLabel('Email').fill(role+'@unipass.test');
      await page.getByLabel('Password').fill('ChangeMe123!');
      await page.getByRole('button',{name:'Sign in',exact:true}).click();
      await page.getByRole('link',{name:'CoICT',exact:true}).click();
      await page.getByLabel('Language',{exact:true}).selectOption('sw');
      if (role === 'administrator') {
        await page.getByRole('link',{name:'Simamia ufikiaji na mihula ya uongozi'}).click();
        await expect(page.getByRole('heading',{name:'Ufikiaji wa wafanyakazi na mihula ya uongozi'})).toBeVisible();
        await page.getByLabel('Jina la muhula').fill('Swahili test term');
        const local = (days: number) => new Date(Date.now() + days * 86_400_000 + 10_800_000).toISOString().slice(0,16);
        await page.getByLabel('Unaanza',{exact:true}).fill(local(1));
        await page.getByLabel('Unaisha',{exact:true}).fill(local(2));
        await page.getByRole('button',{name:'Anzisha muhula'}).click();
        await expect(page.getByRole('status')).toContainText('Muhula umeanzishwa.');
        await expect(page.getByRole('combobox',{name:'Jukumu',exact:true}).locator('option[value="organizer"]')).toHaveText('Mwandaaji');
        await expect(page.getByRole('button',{name:'Tengeneza mwaliko'})).toBeVisible();
      } else {
        await page.getByRole('link',{name:'Angalia na pakua ripoti'}).click();
        await expect(page.getByRole('heading',{name:'Ripoti za jumuiya'})).toBeVisible();
        await expect(page.getByRole('heading',{name:'Fedha za majaribio'})).toBeVisible();
        await expect(page.getByRole('link',{name:'Pakua PDF'})).toBeVisible();
        const csv = await page.getByRole('link',{name:'Pakua CSV'}).getAttribute('href');
        const exportResponse = await page.request.get(csv!);
        expect(exportResponse.status()).toBe(200);
        expect(await exportResponse.text()).toContain('Malipo ya tiketi');
        await expect(page.getByLabel('Kuanzia',{exact:true})).toHaveAttribute('type','date');
      }
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('lang','sw');
    } finally {
      await context.close();
    }
  }
});
