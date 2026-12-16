import { expect, test, type Page } from '@playwright/test';

const baseURL = process.env.UNIPASS_E2E_URL ?? 'http://127.0.0.1:8000';

async function signIn(page: Page, account: string) {
  await page.goto('/login');
  await page.getByLabel('Email').fill(account + '@unipass.test');
  await page.getByLabel('Password').fill('ChangeMe123!');
  await page.getByRole('button', {name:'Sign in', exact:true}).click();
  await expect(page.getByRole('heading', {name:/^Welcome,/})).toBeVisible();
}

test('mobile student buys and opens a QR ticket; a scanner admits it once', async ({ page, browser }) => {
  await page.setViewportSize({width:390, height:844});
  await signIn(page, 'demo');
  await page.getByRole('link', {name:'Explore campus'}).click();
  const event = page.getByRole('article').filter({hasText:'CoICT Innovation Week'});
  await expect(event.getByText(/Sandbox total: TZS 5,250/)).toBeVisible();
  await expect(event.getByText(/Service fee: TZS 250/)).toBeVisible();
  await event.getByRole('button', {name:'Get sandbox ticket'}).first().click();
  await expect(event.getByRole('status')).toContainText('No money was charged.');
  await event.getByRole('link', {name:'Open ticket wallet'}).click();
  const ticket = page.getByRole('article').filter({hasText:'CoICT Innovation Week'}).first();
  const download = page.waitForEvent('download');
  await ticket.getByRole('link', {name:'Download admission ticket (PDF)'}).click();
  expect((await download).suggestedFilename()).toMatch(/^unipass-ticket-[0-9A-Z]{26}\.pdf$/);
  await ticket.getByRole('button', {name:'Show ticket code'}).click();
  await expect(ticket.getByRole('img', {name:'UniPass QR admission ticket'})).toBeVisible();
  const code = await ticket.locator('code').innerText();
  expect(code).toMatch(/^v1\.[A-Za-z0-9-]+\.[0-9a-f]{64}$/);

  const scanner = await browser.newPage({ baseURL });
  try {
    await signIn(scanner, 'scanner');
    await scanner.getByRole('link', {name:'CoICT', exact:true}).click();
    const gate = scanner.getByRole('heading', {name:'Gate check-in'});
    await expect(gate).toBeVisible();
    await scanner.getByLabel('Event', {exact:true}).selectOption({label:'CoICT Innovation Week'});
    await scanner.getByLabel('Ticket code').fill(code);
    await scanner.getByRole('button', {name:'Validate ticket'}).click();
    await expect(scanner.getByRole('status')).toContainText('Valid. Attendance recorded.');
    await scanner.getByLabel('Ticket code').fill(code);
    await scanner.getByRole('button', {name:'Validate ticket'}).click();
    await expect(scanner.getByRole('alert')).toContainText('Already checked in.');
  } finally {
    await scanner.close();
  }
});

test('staff reporting buttons respect role and finance exports download', async ({ page, browser }) => {
  await signIn(page,'finance');
  await page.getByRole('link', {name:'CoICT', exact:true}).click();
  await page.getByRole('link', {name:'View reports and exports'}).click();
  await expect(page.getByRole('heading',{name:'Sandbox finance'})).toBeVisible();
  for (const format of ['csv','pdf','xlsx']) {
    const file = page.waitForEvent('download');
    await page.getByRole('link', {name:`Download ${format.toUpperCase()}`}).click();
    const download = await file;
    expect(download.suggestedFilename().startsWith('unipass-report-')).toBeTruthy();
    expect(download.suggestedFilename().endsWith('.'+format)).toBeTruthy();
    expect(await download.failure()).toBeNull();
  }

  const organizer = await browser.newPage({ baseURL });
  try {
    await signIn(organizer,'organizer');
    await organizer.getByRole('link', {name:'CoICT', exact:true}).click();
    await organizer.getByRole('link', {name:'View reports and exports'}).click();
    await expect(organizer.getByRole('heading', {name:'Organization reports'})).toBeVisible();
    await expect(organizer.getByRole('heading', {name:'Sandbox finance'})).toHaveCount(0);
  } finally {
    await organizer.close();
  }
});

async function postJson(page: Page, path: string, body: Record<string, unknown>, key = '') {
  return page.evaluate(async ({path, body, key}) => {
    const csrf = document.cookie.split('; ').find(item => item.startsWith('XSRF-TOKEN='));
    const headers: Record<string, string> = { Accept:'application/json', 'Content-Type':'application/json' };
    if (csrf) headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf.slice('XSRF-TOKEN='.length));
    if (key) headers['Idempotency-Key'] = key;
    const response = await fetch(path, {method:'POST', headers, body:JSON.stringify(body)});
    return {status:response.status, data:await response.json()};
  }, {path, body, key});
}

test('MySQL prevents overselling the last ticket and double admission under concurrent requests', async ({ page, browser }) => {
  test.skip(process.env.DB_CONNECTION !== 'mysql', 'Concurrency acceptance requires the MySQL service.');
  await signIn(page, 'organizer');
  const workspace = await page.getByRole('link', {name:'CoICT', exact:true}).getAttribute('href');
  const organization_id = Number(workspace?.split('/').pop());
  expect(organization_id).toBeGreaterThan(0);
  const first = new Date(Date.now() + 86_400_000);
  const last = new Date(Date.now() + 172_800_000);
  const slug = 'concurrency-' + Date.now();
  const event = await postJson(page, '/api/events', {organization_id, title:'Last ticket acceptance', slug, starts_at:first.toISOString(), ends_at:last.toISOString(), capacity:1});
  expect(event.status).toBe(201);
  const category = await postJson(page, '/api/events/' + event.data.id + '/ticket-categories', {name:'General', price_minor:1000, inventory:1, per_order_limit:1});
  expect(category.status).toBe(201);
  expect((await postJson(page,'/api/events/' + event.data.id + '/publish',{})).status).toBe(200);

  const buyer = await browser.newPage({ baseURL });
  const other = await browser.newPage({ baseURL });
  try {
    await Promise.all([signIn(buyer, 'demo'), signIn(other, 'scanner')]);
    const purchasePath = '/api/ticket-categories/' + category.data.id + '/purchase';
    const purchases = await Promise.all([
      postJson(buyer, purchasePath, {quantity:1}, slug + '-first'),
      postJson(other, purchasePath, {quantity:1}, slug + '-second'),
    ]);
    expect(purchases.map(result => result.status).sort()).toEqual([201, 409]);
    const winner = purchases[0].status === 201 ? buyer : other;
    await winner.goto('/wallet');
    const ticket = winner.getByRole('article').filter({hasText:'Last ticket acceptance'});
    await ticket.getByRole('button', {name:'Show ticket code'}).click();
    const token = await ticket.locator('code').innerText();
    const body = {public_id:token.split('.')[1], token};
    const scanPath = '/api/events/' + event.data.id + '/scan';
    const scans = await Promise.all([postJson(other, scanPath, body), postJson(other, scanPath, body)]);
    expect(scans.map(result => result.status)).toEqual([200, 200]);
    expect(scans.map(result => result.data.result).sort()).toEqual(['already_used','valid']);
  } finally {
    await Promise.all([buyer.close(), other.close()]);
  }
});

test('MySQL issues only one ticket when two buyers choose the same assigned seat', async ({ page, browser }) => {
  test.skip(process.env.DB_CONNECTION !== 'mysql', 'Concurrent seat checkout requires MySQL.');
  await signIn(page, 'organizer');
  const workspace = await page.getByRole('link', {name:'CoICT', exact:true}).getAttribute('href');
  const organization_id = Number(workspace?.split('/').pop());
  expect(organization_id).toBeGreaterThan(0);
  const slug = 'assigned-seat-race-' + Date.now();
  const title = 'Assigned seat acceptance ' + slug;
  const event = await postJson(page, '/api/events', {
    organization_id, title, slug,
    starts_at:new Date(Date.now()+86_400_000).toISOString(),
    ends_at:new Date(Date.now()+172_800_000).toISOString(), capacity:2,
  });
  expect(event.status).toBe(201);
  const eventPath = '/api/events/' + event.data.id;
  const category = await postJson(page, eventPath + '/ticket-categories', {
    name:'Reserved', price_minor:1000, inventory:2, per_order_limit:1,
  });
  expect(category.status).toBe(201);
  expect((await postJson(page, eventPath + '/seating', {count:2})).status).toBe(201);
  expect((await postJson(page, eventPath + '/publish', {})).status).toBe(200);
  const buyerPages = await Promise.all([browser.newPage({baseURL}), browser.newPage({baseURL})]);
  try {
    await Promise.all([signIn(buyerPages[0], 'demo'), signIn(buyerPages[1], 'scanner')]);
    const seatMap = await (await buyerPages[0].request.get(eventPath + '/seats')).json();
    expect(seatMap.seats).toHaveLength(2);
    const seat_id = seatMap.seats[0].id;
    const holds = await Promise.all(buyerPages.map(buyer => postJson(buyer, eventPath + '/seat-holds', {seat_id})));
    expect(holds.map(hold => hold.status).sort()).toEqual([201, 409]);
    const winner = holds.findIndex(hold => hold.status === 201);
    const purchase = await postJson(buyerPages[winner], '/api/ticket-categories/' + category.data.id + '/purchase',
      {quantity:1, seat_hold_key:holds[winner].data.hold_key}, slug);
    expect(purchase.status).toBe(201);
    expect(purchase.data.tickets).toHaveLength(1);
    const loser = buyerPages[1-winner];
    const after = await (await loser.request.get(eventPath + '/seats')).json();
    expect(after.seats.some((seat: {id: number}) => seat.id === seat_id)).toBe(false);
    expect(after.seats.some((seat: {id: number}) => seat.id === seatMap.seats[1].id)).toBe(true);
    await Promise.all(buyerPages.map(buyer => buyer.goto('/wallet')));
    await expect(buyerPages[winner].getByRole('article').filter({hasText:title})).toHaveCount(1);
    await expect(loser.getByRole('article').filter({hasText:title})).toHaveCount(0);
    const nextSeat = seatMap.seats[1].id;
    const second = await postJson(buyerPages[winner], eventPath + '/seat-holds', {seat_id:nextSeat});
    expect(second.status).toBe(201);
    expect((await postJson(buyerPages[winner], '/api/ticket-categories/' + category.data.id + '/purchase',
      {quantity:1, seat_hold_key:second.data.hold_key}, slug + '-second')).status).toBe(201);
    const queuePath = '/api/ticket-categories/' + category.data.id + '/waitlist';
    const joined = await postJson(loser, queuePath, {operation:'join', quantity:1});
    expect(joined.status).toBe(200);
    expect(joined.data.position).toBe(1);
    await buyerPages[winner].reload();
    const pageData = await buyerPages[winner].locator('#app').getAttribute('data-page');
    const payment = JSON.parse(pageData!).props.payments.find((payment:{title:string}) => payment.title === title);
    const request = await postJson(buyerPages[winner], '/api/payments/' + payment.id + '/refund', {});
    expect(request.status).toBe(201);
    const approver = await browser.newPage({baseURL});
    try {
      await signIn(approver,'approver');
      expect((await postJson(approver, '/api/refunds/' + request.data.id + '/decision', {decision:'approved'})).status).toBe(200);
    } finally { await approver.close(); }
    const [claim, bypass] = await Promise.all([
      postJson(loser, queuePath, {operation:'claim'}),
      postJson(buyerPages[winner], eventPath + '/seat-holds', {seat_id:nextSeat}),
    ]);
    expect(claim.status).toBe(200);
    expect(bypass.status).toBe(409);
    await loser.goto('/wallet');
    await loser.getByRole('button',{name:'Complete sandbox checkout',exact:true}).click();
    await expect(loser.getByRole('article').filter({hasText:title})).toHaveCount(1);
  } finally {
    await Promise.all(buyerPages.map(buyer => buyer.close()));
  }
});

test('authorized gate synchronizes a real ticket from the encrypted offline scanner', async ({ page, browser }) => {
  await signIn(page, 'demo');
  await page.getByRole('link', {name:'Explore campus'}).click();
  const event = page.getByRole('article').filter({hasText:'CoICT Innovation Week'});
  await event.getByRole('button', {name:'Get sandbox ticket'}).first().click();
  await event.getByRole('link', {name:'Open ticket wallet'}).click();
  const ticket = page.getByRole('article').filter({hasText:'CoICT Innovation Week'}).first();
  await ticket.getByRole('button', {name:'Show ticket code'}).click();
  const code = await ticket.locator('code').innerText();

  const gateContext = await browser.newContext({baseURL});
  try {
    const gate = await gateContext.newPage();
    await signIn(gate, 'scanner');
    await gate.getByRole('link', {name:'CoICT', exact:true}).click();
    await gate.getByRole('link', {name:'Open installable offline scanner'}).click();
    await expect(gate.getByText('Offline app ready.')).toBeVisible();
    await expect.poll(() => gate.evaluate(() => Boolean(navigator.serviceWorker.controller))).toBe(true);
    const secret = 'fixture gate scanner passphrase';
    await gate.getByLabel('Offline passphrase').fill(secret);
    await gate.getByRole('button', {name:'Prepare online'}).click();
    await expect(gate.getByText(/Event [0-9]+ · 0 queued/)).toBeVisible();
    await gateContext.setOffline(true);
    await gate.getByLabel('Ticket code').fill(code);
    await gate.getByRole('button', {name:'Check offline'}).click();
    await expect(gate.getByText(/Event [0-9]+ · 1 queued/)).toBeVisible();
    await gate.reload();
    await gate.getByLabel('Offline passphrase').fill(secret);
    await gate.getByRole('button', {name:'Restore saved queue'}).click();
    await expect(gate.getByText(/Event [0-9]+ · 1 queued/)).toBeVisible();
    await gateContext.setOffline(false);
    await gate.getByRole('button', {name:'Sync queued scans'}).click();
    await expect(gate.getByText('Server accepted 1 of 1.')).toBeVisible();

    await page.reload();
    await expect(page.getByRole('article').filter({hasText:'CoICT Innovation Week'}).first().getByText(/^used$/i)).toBeVisible();
  } finally {
    await gateContext.close();
  }
});

test('organizer sets an EAT sales window and the student sees when sales open', async ({ page, browser }) => {
  await signIn(page, 'organizer');
  const workspace = await page.getByRole('link', {name:'CoICT', exact:true}).getAttribute('href');
  const organization_id = Number(workspace?.split('/').pop());
  const slug = 'scheduled-sales-' + Date.now();
  const title = 'Scheduled sales ' + slug;
  const oneHour = 3_600_000;
  const event = await postJson(page, '/api/events', {
    organization_id, title, slug,
    starts_at:new Date(Date.now()+24*oneHour).toISOString(),
    ends_at:new Date(Date.now()+48*oneHour).toISOString(), capacity:5,
  });
  expect(event.status).toBe(201);
  await page.goto(workspace!);
  await page.getByText(title + ' · draft', {exact:true}).click();
  const editor = page.locator('details').filter({has:page.getByText(title + ' · draft', {exact:true})});
  await editor.getByLabel('Category name').fill('Scheduled admission');
  await editor.getByLabel('Price (TZS)').fill('1000');
  await editor.getByLabel('Inventory').fill('5');
  await editor.getByLabel('Sales open (EAT, optional)').fill(new Date(Date.now()+5*oneHour).toISOString().slice(0,16));
  await editor.getByLabel('Sales close (EAT, optional)').fill(new Date(Date.now()+6*oneHour).toISOString().slice(0,16));
  await editor.getByRole('button', {name:'Add ticket category'}).click();
  await expect(editor.getByText(/Scheduled admission/)).toBeVisible();
  await editor.getByRole('button', {name:'Publish event', exact:true}).click();
  await expect(page.getByText(title + ' · published', {exact:true})).toBeVisible();
  const student = await browser.newPage({baseURL});
  try {
    await signIn(student,'demo');
    await student.getByRole('link', {name:'Explore campus'}).click();
    const listing = student.getByRole('article').filter({hasText:title});
    await expect(listing.getByText(/Ticket sales open:/)).toBeVisible();
    await expect(listing.getByRole('button', {name:'Get sandbox ticket'})).toHaveCount(0);
  } finally {
    await student.close();
  }
});

test('student requests part of a sandbox contribution and a separate approver completes it', async ({page,browser}) => {
  await signIn(page,'organizer');
  const workspace = await page.getByRole('link',{name:'CoICT',exact:true}).getAttribute('href');
  const organization_id = Number(workspace?.split('/').pop());
  const title = 'Partial refund fixture ' + Date.now();
  const campaign = await postJson(page,'/api/campaigns',{organization_id,title});
  expect(campaign.status).toBe(201);
  expect((await postJson(page,`/api/campaigns/${campaign.data.id}/publish`,{})).data.status).toBe('pending_approval');
  const administrator = await browser.newPage({baseURL});
  try {
    await signIn(administrator,'administrator');
    expect((await postJson(administrator,`/api/campaigns/${campaign.data.id}/review`,{decision:'approved'})).data.status).toBe('published');
  } finally {
    await administrator.close();
  }
  const student = await browser.newPage({baseURL});
  const approver = await browser.newPage({baseURL});
  try {
    await Promise.all([signIn(student,'demo'),signIn(approver,'approver')]);
    const contribution = await postJson(student,`/api/campaigns/${campaign.data.id}/contribute`,{amount_minor:5000},'refund-fixture-'+Date.now());
    expect(contribution.status).toBe(201);
    await student.goto('/wallet');
    const payment = student.getByRole('listitem').filter({hasText:title});
    await payment.getByText('Request a refund',{exact:true}).click();
    const original = Number(await payment.getByRole('spinbutton',{name:'Refund amount (TZS)'}).inputValue());
    await payment.getByRole('spinbutton',{name:'Refund amount (TZS)'}).fill('2000');
    const request = student.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/refund'));
    await payment.getByRole('button',{name:'Submit refund request'}).click();
    const result = await request;
    expect(result.status()).toBe(201);
    const refund = await result.json();
    expect(refund.amount_minor).toBe(2000);
    expect((await postJson(approver,`/api/refunds/${refund.id}/decision`,{decision:'approved'})).status).toBe(200);
    await student.reload();
    await payment.getByText('Request a refund',{exact:true}).click();
    await expect(payment.getByRole('spinbutton',{name:'Refund amount (TZS)'})).toHaveValue(String(original-2000));
  } finally {
    await Promise.all([student.close(),approver.close()]);
  }
});

test('the wallet requests a refund for one selected ticket and leaves the other valid', async ({page,browser}) => {
  await signIn(page,'demo');
  const listing = await page.request.get('/api/events');
  expect(listing.ok()).toBeTruthy();
  const {data} = await listing.json();
  const event = data.find((item:{slug:string}) => item.slug === 'coict-innovation-week');
  const category = event.ticket_categories.find((item:{name:string}) => item.name === 'Regular');
  const order = await postJson(page, '/api/ticket-categories/' + category.id + '/purchase', {quantity:2}, 'selected-refund-browser-' + Date.now());
  expect(order.status).toBe(201);
  await page.goto('/wallet');
  const code = order.data.tickets[0].public_id;
  const choice = page.getByRole('checkbox',{name:'Ticket ending ' + code.slice(-8)});
  const options = page.locator('details').filter({has:page.locator('input[name=ticket][value="' + code + '"]')});
  await options.getByText('Request a refund',{exact:true}).click();
  await choice.check();
  const saved = page.waitForResponse(response => /\/api\/payments\/\d+\/refund$/.test(response.url()) && response.request().method() === 'POST');
  await options.getByRole('button',{name:'Submit refund request'}).click();
  const response = await saved;
  expect(response.status()).toBe(201);
  const refund = await response.json();
  const approver = await browser.newPage({baseURL});
  try {
    await signIn(approver,'approver');
    expect((await postJson(approver, '/api/refunds/' + refund.id + '/decision', {decision:'approved'})).status).toBe(200);
  } finally { await approver.close(); }
  const rejected = await page.request.get('/wallet/' + code + '/code');
  expect(rejected.status()).toBe(409);
  const valid = await page.request.get('/wallet/' + order.data.tickets[1].public_id + '/code');
  expect(valid.status()).toBe(200);
});

test('monthly sandbox automation requires an unchecked opt-in and a payment cap', async ({page}) => {
  test.skip(process.env.UNIPASS_SANDBOX_RECURRING_CONTRIBUTIONS !== 'true', 'Requires explicit sandbox simulation.');
  await signIn(page,'demo');
  await page.goto('/');
  const campaign = page.getByRole('article').filter({hasText:'Student Welfare Fund'});
  await campaign.getByText('Plan multiple contributions',{exact:true}).click();
  await campaign.locator('select[name=kind]').selectOption('monthly');
  const auto = campaign.getByRole('checkbox',{name:'Simulate monthly payments automatically'});
  await expect(auto).not.toBeChecked();
  await auto.check();
  await campaign.getByLabel('Maximum per payment, including fees (TZS)',{exact:true}).fill('2500');
  await campaign.getByLabel('Total for installments, or amount per month',{exact:true}).fill('2000');
  await campaign.getByLabel('Number of payments',{exact:true}).fill('2');
  await campaign.getByRole('button',{name:'Create contribution schedule'}).click();
  await expect(campaign.getByRole('status')).toContainText('No payment has been collected.');
  await campaign.getByRole('link',{name:'Open my contribution schedules'}).click();
  await expect(page.getByText('Monthly simulation enabled, up to TZS 2,500 each payment.')).toBeVisible();
});

test('a verified member opts into a fixed campaign roster and withdraws without a payment', async ({page,browser}) => {
  await signIn(page,'organizer');
  const workspace = (await page.getByRole('link',{name:'CoICT',exact:true}).getAttribute('href'))!;
  const organization_id = Number(workspace.split('/').pop());
  const title = 'Roster fixture ' + Date.now();
  const {data:campaign} = await postJson(page,'/api/campaigns',{organization_id,title,fixed_amount_minor:1000});
  expect((await postJson(page,`/api/campaigns/${campaign.id}/publish`,{})).data.status).toBe('pending_approval');
  const admin = await browser.newPage({baseURL});
  const member = await browser.newPage({baseURL});
  try {
    await Promise.all([signIn(admin,'administrator'),signIn(member,'scanner')]);
    expect((await postJson(admin,`/api/campaigns/${campaign.id}/review`,{decision:'approved'})).data.status).toBe('published');
    await member.goto('/#campaigns');
    await member.getByRole('article').filter({hasText:title}).getByRole('link',{name:'My campaign progress'}).click();
    await member.getByRole('checkbox',{name:/I agree to share/}).check();
    await member.getByRole('button',{name:'Share campaign progress'}).click();
    const reference = await member.locator('code').innerText();
    await page.goto(`${workspace}/campaigns/${campaign.id}/participants`);
    await page.getByRole('link',{name:'outstanding',exact:true}).click();
    await expect(page.getByText(reference,{exact:true})).toBeVisible();
    await expect(page.getByText('Demo Gate Scanner',{exact:true})).toHaveCount(0);
    await member.getByRole('button',{name:'Stop sharing progress'}).click();
    await expect(member.getByRole('button',{name:'Share campaign progress'})).toBeVisible();
    await page.reload();
    await expect(page.getByText('No participants for this filter.')).toBeVisible();
  } finally {
    await Promise.all([admin.close(),member.close()]);
  }
});

test('a student claims an adjacent seat group and pays from a single wallet card', async ({page,browser}) => {
  await signIn(page,'organizer');
  const workspace = (await page.getByRole('link',{name:'CoICT',exact:true}).getAttribute('href'))!;
  const title = 'Adjacent group fixture ' + Date.now();
  const {data:event} = await postJson(page,'/api/events',{organization_id:Number(workspace.split('/').pop()),title,slug:'adjacent-'+Date.now(),starts_at:new Date(Date.now()+86_400_000).toISOString(),ends_at:new Date(Date.now()+172_800_000).toISOString()});
  expect((await postJson(page,`/api/events/${event.id}/ticket-categories`,{name:'Group admission',price_minor:5000,inventory:4,per_order_limit:2})).status).toBe(201);
  const {data:source} = await postJson(page,'/api/events',{organization_id:Number(workspace.split('/').pop()),title:'Saved group room '+Date.now(),slug:'saved-room-'+Date.now(),starts_at:new Date(Date.now()+259_200_000).toISOString(),ends_at:new Date(Date.now()+345_600_000).toISOString()});
  const saved = await postJson(page,`/api/events/${source.id}/seating`,{count:4,seats_per_row:2});
  expect(saved.status).toBe(201);
  await page.goto(workspace);
  const editor = page.locator('details').filter({has:page.locator('summary').filter({hasText:title})}).first();
  await editor.locator('summary').first().click();
  await editor.getByText('Add optional assigned seating',{exact:true}).click();
  await editor.getByLabel('Saved venue layout').selectOption(String(saved.data.layout_id));
  await editor.getByRole('button',{name:'Reuse a seating layout'}).click();
  await expect(editor.getByText('4 assigned seats',{exact:true})).toBeVisible();
  expect((await postJson(page,`/api/events/${event.id}/publish`,{})).status).toBe(200);
  const member = await browser.newPage({baseURL});
  try {
    await signIn(member,'scanner');
    await member.goto('/#events');
    const card = member.getByRole('article').filter({hasText:title});
    await card.getByText('Ticket waitlist',{exact:true}).click();
    await card.getByLabel('Group size (joining only)').fill('2');
    await card.getByRole('combobox').selectOption('join');
    await card.getByRole('button',{name:'Update waitlist'}).click();
    await expect(card.getByRole('status')).toContainText('2 ticket');
    await card.getByRole('combobox').selectOption('claim');
    await card.getByRole('button',{name:'Update waitlist'}).click();
    await expect(card.getByRole('status')).toContainText('wallet');
    await member.goto('/wallet');
    const hold = member.getByRole('heading',{name:new RegExp(title+' · Group admission · Seat 1, Seat 2')});
    await expect(hold).toHaveCount(1);
    await member.getByRole('button',{name:'Complete sandbox checkout'}).click();
    await expect(member.getByRole('article').filter({hasText:title})).toHaveCount(2);
  } finally {
    await member.close();
  }
});

test('an organizer opts into public guest checkout and a guest buys without joining', async ({page,browser}) => {
  await signIn(page,'organizer');
  const workspace = (await page.getByRole('link',{name:'CoICT',exact:true}).getAttribute('href'))!;
  const stamp = Date.now();
  const title = 'Guest-ready event '+stamp;
  const {data:event} = await postJson(page,'/api/events',{organization_id:Number(workspace.split('/').pop()),title,slug:'guest-ready-'+stamp,starts_at:new Date(stamp+86_400_000).toISOString(),ends_at:new Date(stamp+172_800_000).toISOString()});
  await page.goto(workspace);
  const editor = page.locator('details').filter({has:page.locator('summary').filter({hasText:title})}).first();
  await editor.locator('summary').first().click();
  await editor.getByLabel('Allow verified guests to buy tickets (public events only)').check();
  const saved = page.waitForResponse(response => response.request().method() === 'PATCH' && response.url().endsWith('/api/events/'+event.id));
  await editor.getByRole('button',{name:'Save event details'}).click();
  expect((await (await saved).json()).allow_guests).toBe(true);
  expect((await postJson(page,`/api/events/${event.id}/ticket-categories`,{name:'Guest admission',price_minor:1000,inventory:3,per_order_limit:1})).status).toBe(201);
  expect((await postJson(page,`/api/events/${event.id}/publish`,{})).status).toBe(200);
  const guest = await browser.newPage({baseURL});
  try {
    await signIn(guest,'guest');
    await guest.goto('/#events');
    const card = guest.getByRole('article').filter({hasText:title});
    await expect(card.getByText('Verified guests can buy tickets')).toBeVisible();
    await expect(card.getByText('Ticket waitlist',{exact:true})).toHaveCount(0);
    await expect(card.getByRole('button',{name:'View member announcements'})).toHaveCount(0);
    await card.getByRole('button',{name:'Get sandbox ticket'}).click();
    await expect(card.getByRole('status')).toContainText('No money was charged.');
    await card.getByRole('link',{name:'Open ticket wallet'}).click();
    await expect(guest.getByRole('heading',{name:title})).toBeVisible();
  } finally {
    await guest.close();
  }
});

test('a second finance reviewer finalizes a sandbox expense', async ({page,browser}) => {
  await signIn(page,'finance');
  const workspace = (await page.getByRole('link',{name:'CoICT',exact:true}).getAttribute('href'))!;
  const description = 'Two-stage expense '+Date.now();
  expect((await postJson(page,'/api/expenses',{organization_id:Number(workspace.split('/').pop()),description,amount_minor:2300})).status).toBe(201);
  const first = await browser.newPage({baseURL});
  const second = await browser.newPage({baseURL});
  const expenseCard = (tab:Page) => tab.getByText(description,{exact:false}).locator('..');
  try {
    await signIn(first,'approver');
    await first.goto(workspace);
    const initial = expenseCard(first);
    await expect(initial.getByText('Awaiting first review',{exact:false})).toBeVisible();
    await initial.getByRole('button',{name:'Record decision'}).click();
    await expect(initial.getByText('pending final approval',{exact:true})).toBeVisible();
    await expect(initial.getByRole('button',{name:'Record decision'})).toHaveCount(0);

    await signIn(second,'final-approver');
    await second.goto(workspace);
    const final = expenseCard(second);
    await final.getByRole('button',{name:'Record decision'}).click();
    await expect(final.getByText('approved',{exact:true})).toBeVisible();
    await expect(final.getByRole('button',{name:'Record decision'})).toHaveCount(0);
  } finally {
    await first.close();
    await second.close();
  }
});

test('tenant branding reaches the campus listing while academic details stay in the student account', async ({page,browser}) => {
  await signIn(page,'administrator');
  await page.getByRole('link',{name:'CoICT',exact:true}).click();
  await page.getByLabel('Public label (optional)').fill('CoICT Campus Events');
  await page.getByLabel('Brand color').selectOption('navy');
  await page.getByRole('button',{name:'Save branding'}).click();
  await expect(page.getByRole('status').filter({hasText:'Branding saved.'})).toBeVisible();
  await page.goto('/#events');
  await expect(page.getByRole('article').filter({hasText:'CoICT Innovation Week'}).getByText('CoICT Campus Events',{exact:true})).toBeVisible();

  const student = await browser.newPage({baseURL});
  try {
    await signIn(student,'demo');
    await student.getByRole('link',{name:'Academic profile'}).click();
    await student.getByLabel('Programme',{exact:true}).fill('Browser-only academic fixture');
    await student.getByLabel('Year of study').fill('3');
    await student.getByRole('button',{name:'Save academic profile'}).click();
    await expect(student.getByRole('status').filter({hasText:'Academic profile saved.'})).toBeVisible();
    await student.reload();
    await expect(student.getByLabel('Programme',{exact:true})).toHaveValue('Browser-only academic fixture');
    await expect(student.getByLabel('Year of study')).toHaveValue('3');

    await page.goto('/settings/profile');
    await expect(page.getByLabel('Programme',{exact:true})).toHaveValue('');
  } finally {
    await student.close();
  }
});

test('the notification inbox displays confirmed receipts in Kiswahili', async ({page}) => {
  await signIn(page,'demo');
  await page.goto('/#events');
  const event = page.getByRole('article').filter({hasText:'CoICT Innovation Week'});
  await event.getByRole('button',{name:'Get sandbox ticket'}).first().click();
  await expect(event.getByRole('status')).toContainText('No money was charged.');
  await page.goto('/dashboard');
  await page.getByLabel('Language').selectOption('sw');
  await page.reload();
  await expect(page.getByRole('heading',{name:'Malipo ya tiketi yamethibitishwa'}).first()).toBeVisible();
  await expect(page.getByText(/Hakuna fedha halisi zilizotozwa/).first()).toBeVisible();
});
