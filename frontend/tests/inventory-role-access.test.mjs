import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const roleAccessSource = await readFile(
  new URL('../src/lib/auth/roleAccess.ts', import.meta.url),
  'utf8',
).then((s) => s.replace(/\r\n/g, '\n'));

const inventoryPageSource = await readFile(
  new URL('../src/app/pages/Inventory.tsx', import.meta.url),
  'utf8',
).then((s) => s.replace(/\r\n/g, '\n'));

const pepScheduleSource = await readFile(
  new URL('../src/app/pages/PEPSchedule.tsx', import.meta.url),
  'utf8',
).then((s) => s.replace(/\r\n/g, '\n'));

test('nurse_vaccinator has read-only Inventory access and no manual Record Usage or stock adjustment permission', () => {
  assert.doesNotMatch(roleAccessSource, /inventory\.record_usage/);
  assert.match(roleAccessSource, /nurse_vaccinator:\s*\[[\s\S]*?'\/inventory'[\s\S]*?\]/);
  assert.match(roleAccessSource, /'inventory\.create': \['clinic_admin'\]/);
  assert.match(roleAccessSource, /'inventory\.update': \['clinic_admin'\]/);
  assert.match(roleAccessSource, /'inventory\.delete': \['clinic_admin'\]/);
  assert.match(roleAccessSource, /'inventory\.adjust_stock': \['clinic_admin'\]/);
});

test('Inventory page hides manual Record Usage / StockAdjustmentModal behind clinic_admin adjust_stock permission while preserving View Lots', () => {
  assert.doesNotMatch(inventoryPageSource, /inventory\.record_usage/);
  assert.doesNotMatch(inventoryPageSource, /Record Usage/);
  assert.match(inventoryPageSource, /const canAdjustStock = canPerformAction\(currentUser\?\.role, 'inventory\.adjust_stock'\)/);
  assert.match(inventoryPageSource, /const hasMoreMenu = canAdjustStock \|\| canUpdateInventory \|\| canDeleteInventory;/);
  assert.match(inventoryPageSource, /\{canAdjustStock && \(\s*<button[\s\S]*?<span>Adjust Stock<\/span>/);
  assert.match(inventoryPageSource, /\{showAdjustModal && canAdjustStock && adjustingItem && \(/);
  assert.match(inventoryPageSource, /<span>View Lots<\/span>/);
});

test('PEP Schedule Record Dose remains enabled for nurse_vaccinator and clinic_admin', () => {
  assert.match(roleAccessSource, /'pep\.update': \['clinic_admin', 'nurse_vaccinator'\]/);
  assert.match(pepScheduleSource, /const canUpdatePep = canPerformAction\(currentUser\?\.role, 'pep\.update'\)/);
  assert.match(pepScheduleSource, /pepScheduleAPI\.recordDose/);
});

test('doctor remains read-only for both Inventory and PEP Schedule', () => {
  assert.match(roleAccessSource, /doctor:\s*\[[\s\S]*?'\/inventory'[\s\S]*?\]/);
  assert.doesNotMatch(roleAccessSource, /'pep\.update': \[[^\]]*'doctor'/);
  assert.doesNotMatch(roleAccessSource, /'inventory\.adjust_stock': \[[^\]]*'doctor'/);
});
