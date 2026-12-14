import assert from 'node:assert/strict';
import { test } from 'node:test';
import { normalizeFailure, operationId } from '../../ui/admin/transport.ts';

test('generates version-four operation IDs', () => {
  const identifiers = Array.from({ length: 25 }, operationId);
  assert.equal(new Set(identifiers).size, identifiers.length);
  for (const value of identifiers) assert.match(value, /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
});

test('preserves definitive server conflicts and treats ambiguous failures as uncertain', () => {
  const conflict = normalizeFailure({code:'tmx_conflict',message:'Reload the current version.',data:{status:409}}, 'fallback');
  assert.equal(conflict.status, 409);
  assert.equal(conflict.uncertain, false);
  assert.equal(conflict.message, 'Reload the current version.');
  for (const error of [new Error('network'), {status: 503}, {code:'tradematrix_outcome_unknown',data:{status:503}}]) {
    const failure = normalizeFailure(error, 'fallback');
    assert.equal(failure.uncertain, true);
    assert.equal(failure.message, 'fallback');
  }
});
