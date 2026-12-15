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
