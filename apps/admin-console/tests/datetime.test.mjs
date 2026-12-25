import test from 'node:test';
import assert from 'node:assert/strict';
import {formatUtcTime} from '../src/datetime.mjs';

test('UTC timestamps display in Beijing time',()=>{
 assert.equal(formatUtcTime('2026-12-23 09:08:19'),'2026-12-23 17:08:19');
 assert.equal(formatUtcTime('2026-12-23T09:08:19Z'),'2026-12-23 17:08:19');
 assert.equal(formatUtcTime('2026-12-23T17:08:19+08:00'),'2026-12-23 17:08:19');
 assert.equal(formatUtcTime('2026-12-23 20:30:00'),'2026-12-24 04:30:00');
 assert.equal(formatUtcTime('2026-12-31 20:00:00'),'2027-01-01 04:00:00');
 assert.equal(formatUtcTime(null),'—');
 assert.equal(formatUtcTime('invalid'),'—');
});
