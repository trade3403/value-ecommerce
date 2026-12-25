import test from 'node:test';
import assert from 'node:assert/strict';
import {legalDocsRoute,parseLegalRoute} from '../src/legal-docs-route.mjs';
test('legal document routes accept list and agreement or privacy editors',()=>{
 assert.deepEqual(parseLegalRoute(legalDocsRoute()),{kind:'list'});
 assert.deepEqual(parseLegalRoute(legalDocsRoute('edit','agreement')),{kind:'edit',doc_key:'agreement'});
 assert.deepEqual(parseLegalRoute('#/legal-docs/privacy'),{kind:'edit',doc_key:'privacy'});
 assert.deepEqual(parseLegalRoute('#/legal-docs/other'),{kind:'invalid'});
 assert.equal(parseLegalRoute('#/products'),null);
 assert.equal(legalDocsRoute('edit','agreement'),'#/legal-docs/agreement');
});
