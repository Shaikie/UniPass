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

test('Kiswahili carries into staff access, reports, analytics and sandbox billing', async ({browser}) => {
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
        await page.goto('/dashboard');
        await page.getByRole('link',{name:'CoICT',exact:true}).click();
        await page.getByRole('link',{name:'Makabidhiano rasmi ya uongozi'}).click();
        await expect(page.getByRole('heading',{name:'Makabidhiano rasmi ya uongozi'})).toBeVisible();
        await expect(page.getByRole('heading',{name:'Sajili nafasi kwa muhula wa sasa'})).toBeVisible();
        await expect(page.getByRole('heading',{name:'Rekodi za makabidhiano'})).toBeVisible();
        await page.getByRole('link',{name:'Rudi kwa CoICT'}).click();
        await page.getByRole('link',{name:'Ankara za mpango wa taasisi'}).click();
        await expect(page.getByRole('heading',{name:'Ankara za mpango wa taasisi'})).toBeVisible();
        const plan = page.getByRole('combobox',{name:'Mpango',exact:true});
        await plan.selectOption('campus');
        await page.getByRole('button',{name:'Andaa ankara ya majaribio'}).click();
        await expect(page.getByText(/campus.*Inasubiri/)).toBeVisible();
        await plan.selectOption('institution');
        await page.getByRole('button',{name:'Andaa ankara ya majaribio'}).click();
        await expect(page.getByRole('alert')).toHaveText('Ankara ya mpango mwingine tayari inasubiri ukaguzi wa msimamizi.');
      } else {
        await page.getByRole('link',{name:'Angalia na pakua ripoti'}).click();
        await expect(page.getByRole('heading',{name:'Ripoti za jumuiya'})).toBeVisible();
        await expect(page.getByRole('heading',{name:'Fedha za majaribio'})).toBeVisible();
        await expect(page.getByRole('combobox',{name:'Kundi la malipo'}).locator('option[value=marketplace]')).toHaveText('Malipo ya sokoni');
        await expect(page.getByRole('combobox',{name:'Kundi la malipo'}).locator('option[value=institution]')).toHaveText('Ankara za taasisi');
        await expect(page.getByRole('link',{name:'Pakua PDF'})).toBeVisible();
        const csv = await page.getByRole('link',{name:'Pakua CSV'}).getAttribute('href');
        const exportResponse = await page.request.get(csv!);
        expect(exportResponse.status()).toBe(200);
        expect(await exportResponse.text()).toContain('Malipo ya tiketi');
        await expect(page.getByLabel('Kuanzia',{exact:true})).toHaveAttribute('type','date');
        await page.goto('/dashboard');
        await page.getByRole('link',{name:'CoICT',exact:true}).click();
        await page.getByRole('link',{name:'Takwimu za matukio'}).click();
        await expect(page.getByRole('heading',{name:'Takwimu za matukio ya CoICT'})).toBeVisible();
        await expect(page.getByText('Usajili umefunguliwa',{exact:true}).first()).toBeVisible();
        await expect(page.getByText(/Tiketi [0-9]+ zimetolewa/).first()).toBeVisible();
      }
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('lang','sw');
    } finally {
      await context.close();
    }
  }
});

test('Kiswahili covers institution onboarding and contribution schedules', async ({page}) => {
  await page.goto('/login');
  await page.getByLabel('Email').fill('demo@unipass.test');
  await page.getByLabel('Password').fill('ChangeMe123!');
  await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await page.getByLabel('Language',{exact:true}).selectOption('sw');
  await page.getByRole('link',{name:'Usajili wa chuo kikuu',exact:true}).click();
  await expect(page.getByRole('heading',{name:'Omba nafasi ya kazi ya chuo kikuu'})).toBeVisible();
  await page.getByLabel('Jina la chuo kikuu').fill('Language test university');
  const slug = page.getByLabel(/Kitambulisho cha nafasi ya kazi/);
  await slug.fill('coict');
  await page.getByRole('button',{name:'Wasilisha ombi la usajili'}).click();
  await expect(page.getByRole('alert')).toHaveText('Chagua kitambulisho cha taasisi ambacho hakijatumika.');
  await slug.fill('language-test-university');
  await page.getByRole('button',{name:'Wasilisha ombi la usajili'}).click();
  await expect(page.getByText(/Language test university.*Inasubiri/)).toBeVisible();
  await page.goto('/contribution-schedules');
  await expect(page.getByRole('heading',{name:'Ratiba zangu za michango'})).toBeVisible();
  await expect(page.getByText(/Ratiba hazikati pesa halisi/)).toBeVisible();
});

test('an organizer can create a draft and see duplicate-link errors in Kiswahili', async ({page}) => {
  await page.goto('/login');
  await page.getByLabel('Email').fill('organizer@unipass.test');
  await page.getByLabel('Password').fill('ChangeMe123!');
  await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await page.getByRole('link',{name:'CoICT',exact:true}).click();
  await page.getByLabel('Language',{exact:true}).selectOption('sw');
  await page.getByText('Unda tukio',{exact:true}).click();
  const form = page.locator('form').filter({has:page.getByRole('button',{name:'Unda rasimu',exact:true})});
  const local = (days:number) => new Date(Date.now() + days * 86_400_000 + 10_800_000).toISOString().slice(0,16);
  const slug = 'sw-organizer-draft-' + Date.now();
  const fill = async () => {
    await form.getByLabel('Jina la tukio',{exact:true}).fill('Organizer language fixture');
    await form.getByLabel('Mwanzo (saa za Dar es Salaam)',{exact:true}).fill(local(3));
    await form.getByLabel('Mwisho (saa za Dar es Salaam)',{exact:true}).fill(local(4));
    await form.getByLabel(/Jina fupi la kiungo/).fill(slug);
  };
  await fill();
  await form.getByRole('button',{name:'Unda rasimu'}).click();
  await expect(form.getByRole('status')).toHaveText('Rasimu imeundwa.');
  await expect(page.getByText(/Organizer language fixture.*Rasimu/)).toBeVisible();
  await fill();
  await form.getByRole('button',{name:'Unda rasimu'}).click();
  await expect(form.getByRole('alert')).toHaveText('Jina hilo fupi la kiungo cha tukio tayari linatumika.');
});

test('a campaign with an EAT deadline is submitted and independently approved in Kiswahili', async ({page,browser}) => {
  await page.goto('/login');
  await page.getByLabel('Email').fill('organizer@unipass.test');
  await page.getByLabel('Password').fill('ChangeMe123!');
  await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await page.getByRole('link',{name:'CoICT',exact:true}).click();
  await page.getByLabel('Language',{exact:true}).selectOption('sw');
  const title = 'Campaign browser ' + Date.now();
  const deadline = new Date(Date.now() + 3 * 86_400_000 + 10_800_000).toISOString().slice(0,16);
  const create = page.locator('form').filter({has:page.getByRole('button',{name:'Unda rasimu ya kampeni',exact:true})});
  await create.getByLabel('Jina la kampeni').fill(title);
  await create.getByLabel(/Mwisho wa kampeni/).fill(deadline);
  await create.getByRole('button',{name:'Unda rasimu ya kampeni'}).click();
  const card = page.locator('div.rounded-lg').filter({has:page.getByText(title+' · Rasimu',{exact:true})});
  await card.getByText('Hariri rasimu ya kampeni',{exact:true}).click();
  await expect(card.getByLabel(/Mwisho wa kampeni/)).toHaveValue(deadline);
  await card.getByLabel('Jina la kampeni').fill(title+' updated');
  await card.getByRole('button',{name:'Hifadhi rasimu ya kampeni'}).click();
  const edited = page.locator('div.rounded-lg').filter({has:page.getByText(title+' updated · Rasimu',{exact:true})});
  await edited.getByRole('button',{name:'Wasilisha kampeni kwa idhini'}).click();
  await expect(page.getByText(title+' updated · Inasubiri idhini',{exact:true})).toBeVisible();
  const admin = await browser.newPage({baseURL:process.env.UNIPASS_E2E_URL ?? 'http://127.0.0.1:8000'});
  try {
    await admin.goto('/login');
    await admin.getByLabel('Email').fill('administrator@unipass.test');
    await admin.getByLabel('Password').fill('ChangeMe123!');
    await admin.getByRole('button',{name:'Sign in',exact:true}).click();
    await admin.getByRole('link',{name:'CoICT',exact:true}).click();
    await admin.getByLabel('Language',{exact:true}).selectOption('sw');
    const review = admin.locator('details').filter({has:admin.getByText(title+' updated',{exact:true})});
    await review.locator('summary').click();
    await review.getByLabel('Uamuzi',{exact:true}).selectOption('approved');
    await review.getByRole('button',{name:'Rekodi uamuzi wa kampeni'}).click();
    await expect(review).toHaveCount(0);
  } finally {
    await admin.close();
  }
  await page.reload();
  await expect(page.getByText(title+' updated · Imechapishwa',{exact:true})).toBeVisible();
  await expect(page.getByText('Michango iliyothibitishwa baada ya marejesho',{exact:true}).first()).toBeVisible();
  await expect(page.getByText('Michango iliyopangwa ni ya hiari na haihesabiwi kama fedha zilizopokelewa.',{exact:true}).first()).toBeVisible();
});
