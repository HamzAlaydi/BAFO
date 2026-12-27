#!/usr/bin/env node
// Runs the CloudFront Function of infra/aws/stacks/cdn.yml (WwwRedirectFunction, the FunctionCode
// block as deployed) against sample viewer requests. Read-only, no AWS call; part of
// scripts/aws/validate-stacks.sh.
//   node scripts/aws/test-www-redirect.js
'use strict';
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const template = path.join(__dirname, '../../infra/aws/stacks/cdn.yml');
const lines = fs.readFileSync(template, 'utf8').split('\n');
const start = lines.findIndex((l) => /^\s+FunctionCode: \|\s*$/.test(l));
assert.notStrictEqual(start, -1, 'no FunctionCode block in cdn.yml');
const keyIndent = lines[start].search(/\S/);
const body = [];
for (const line of lines.slice(start + 1)) {
  if (line.trim() !== '' && line.search(/\S/) <= keyIndent) break;
  body.push(line);
}
const indent = Math.min(...body.filter((l) => l.trim() !== '').map((l) => l.search(/\S/)));
const code = body.map((l) => l.slice(indent)).join('\n');
// The function runs in CloudFront's own runtime (cloudfront-js-2.0); its code is plain ES5 plus
// String.prototype.replace with a callback, which node runs the same way.
const handler = new Function(`${code}\nreturn handler;`)();

const event = (host, uri, querystring = {}) => ({
  version: '1.0',
  context: { eventType: 'viewer-request' },
  viewer: { ip: '198.51.100.11' },
  request: { method: 'GET', uri, querystring, headers: host === null ? {} : { host: { value: host } }, cookies: {} },
});
const location = (response) => response.headers.location.value;
const cases = [];
const check = (name, fn) => cases.push([name, fn]);

check('other hosts pass through unchanged', () => {
  for (const host of ['bafo.sa', 'BAFO.SA', 'api.bafo.sa', 'd111111abcdef8.cloudfront.net', null]) {
    const e = event(host, '/x', { a: { value: '1' } });
    assert.strictEqual(handler(e), e.request, String(host));
  }
});
check('www goes to the apex with 301', () => {
  const r = handler(event('www.bafo.sa', '/'));
  assert.strictEqual(r.statusCode, 301);
  assert.strictEqual(location(r), 'https://bafo.sa/');
  assert.strictEqual(r.headers['cache-control'].value, 'max-age=3600');
  assert.strictEqual(location(handler(event('WWW.Bafo.SA', '/en/tenders/12'))), 'https://bafo.sa/en/tenders/12');
});
check('encoded path and query are kept as sent', () => {
  const r = handler(event('www.bafo.sa', '/a%20b/%D8%A8', {
    q: { value: 'a%20b+c' }, ref: { value: 'x%2Fy' }, empty: { value: '' }, b64: { value: 'YQ==' },
  }));
  assert.strictEqual(location(r), 'https://bafo.sa/a%20b/%D8%A8?q=a%20b+c&ref=x%2Fy&empty=&b64=YQ%3D%3D');
});
check('repeated query parameters are all kept', () => {
  const r = handler(event('www.bafo.sa', '/s', { tag: { value: 'a', multiValue: [{ value: 'a' }, { value: 'b' }] } }));
  assert.strictEqual(location(r), 'https://bafo.sa/s?tag=a&tag=b');
});
check('unsafe or decoded characters are percent-encoded', () => {
  const r = handler(event('www.bafo.sa', '/بافو "x"', { 'k&': { value: 'v#1 & 100%' } }));
  assert.strictEqual(location(r), `https://bafo.sa/${encodeURIComponent('بافو')}%20%22x%22?k%26=v%231%20%26%20100%25`);
});
check('a malformed path falls back to the apex home page', () => {
  assert.strictEqual(location(handler(event('www.bafo.sa', '/\uD800'))), 'https://bafo.sa/');
});

let failed = 0;
for (const [name, fn] of cases) {
  try {
    fn();
    console.log(`ok   ${name}`);
  } catch (error) {
    failed += 1;
    console.log(`FAIL ${name}: ${error.message}`);
  }
}
process.exit(failed ? 1 : 0);
