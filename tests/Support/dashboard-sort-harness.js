#!/usr/bin/env node
'use strict';

/**
 * Test harness: evaluates the dashboard board comparators from a generated
 * HTML file with Node.js (no browser needed).
 *
 * Usage:
 *   node dashboard-sort-harness.js <dashboard.html> <comparatorName>
 *
 * The harness extracts the `TASKS` array and the comparator functions
 * (tsOf, tsDescCompare, sortByCreatedDesc, sortByClosedDesc) from the HTML
 * by brace counting, re-defines them in a fresh function scope, sorts the
 * tasks and prints the resulting id order as a JSON array.
 *
 * Note: brace counting treats the source as plain text, so an unbalanced
 * `{`/`}` inside a regex or string literal would break extraction. The
 * dashboard tsOf regex keeps its `{n}` quantifiers balanced on purpose.
 */

const fs = require('fs');

const COMPARATOR_FNS = ['tsOf', 'tsDescCompare', 'sortByCreatedDesc', 'sortByClosedDesc'];

function extractFn(source, name) {
  const start = source.indexOf('function ' + name + '(');
  if (start < 0) throw new Error('function ' + name + ' not found in HTML');
  let i = source.indexOf('{', start);
  let depth = 0;
  for (; i < source.length; i++) {
    if (source[i] === '{') depth++;
    else if (source[i] === '}') {
      depth--;
      if (depth === 0) return source.slice(start, i + 1);
    }
  }
  throw new Error('unbalanced braces in function ' + name);
}

function extractTasks(source) {
  const decl = source.indexOf('const TASKS =');
  if (decl < 0) throw new Error('TASKS declaration not found in HTML');
  const arrAt = source.indexOf('[', decl);
  let depth = 0;
  for (let i = arrAt; i < source.length; i++) {
    if (source[i] === '[') depth++;
    else if (source[i] === ']') {
      depth--;
      if (depth === 0) return JSON.parse(source.slice(arrAt, i + 1));
    }
  }
  throw new Error('unbalanced brackets in TASKS array');
}

const html = fs.readFileSync(process.argv[2], 'utf8');
const comparator = process.argv[3];
if (!COMPARATOR_FNS.includes(comparator)) {
  throw new Error('unknown comparator: ' + comparator);
}

const factory = new Function(COMPARATOR_FNS.map(extractFn.bind(null, html)).join('\n')
  + '; return { tsOf, tsDescCompare, sortByCreatedDesc, sortByClosedDesc };');
const cmp = factory()[comparator];
const sorted = extractTasks(html).slice().sort(cmp);
process.stdout.write(JSON.stringify(sorted.map((t) => t.id)));
