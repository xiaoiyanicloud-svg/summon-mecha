import assert from 'node:assert/strict'

// 本区隔离驱动须提供两个合成序列号、分批归还、维修释放和原场景并发凭据。
export function reconcileRentals(run) {
  for (const attempt of ['missingDeposit', 'foreignBinding', 'wrongSerial', 'earlyCompletion', 'lateRebook', 'overlap']) {
    assert.equal(run[attempt].accepted, false, attempt)
    assert.deepEqual(run[attempt].after, run[attempt].before)
  }
  for (const origin of ['sceneFirst', 'rentalFirst']) {
    const records = run[origin]
    assert.equal(records.filter(x => x.confirmed).length, 1)
    assert.deepEqual(records.map(x => x.origin).sort(), ['pc', 'scene'])
  }
  assert.equal(run.shiftedDay.billableDays, 1)
  assert.notEqual(run.shiftedDay.elapsedHours, 24)
  assert.equal(run.handover.devices.length, 2)
  assert.equal(run.firstInspection.available - run.shipped.available, 1)
  assert.equal(run.damage.maintenance - run.firstInspection.maintenance, 1)
  assert.equal(run.repaired.available - run.shipped.available, 2)
  assert.equal(run.repaired.reserved, run.before.reserved)
  assert.equal(run.deposit, run.damageCharge + run.overdueCharge + run.confirmedReturn)
  assert.equal(run.closed.status, 'completed')
  assert.deepEqual(run.closed, run.duplicate)
  assert.deepEqual(run.legacyWhenOff, run.legacyBaseline)
}
