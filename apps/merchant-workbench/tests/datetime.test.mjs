import test from 'node:test';
import assert from 'node:assert/strict';
import {beijingInputToUtc,formatUtcTime,utcToBeijingInput} from '../src/datetime.mjs';

test('UTC timestamps display in Beijing time',()=>{
 assert.equal(formatUtcTime('2026-12-23 09:08:19'),'2026-12-23 17:08:19');
 assert.equal(utcToBeijingInput('2026-12-25 08:44:12'),'2026-12-25T16:44:12');
 assert.equal(beijingInputToUtc('2026-12-25T16:44:12'),'2026-12-25 08:44:12');
});
