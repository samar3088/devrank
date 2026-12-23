// Fails when a file under resources/js uses a name that is neither imported nor
// declared: a component (<Name>) blanks the page on load, a variable in a click
// handler breaks that button. Run: npm run test:jsx
import { readFileSync, readdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

// Both come with @vitejs/plugin-react.
const require = createRequire(import.meta.url);
const { parse } = require('@babel/parser');
const traverse = require('@babel/traverse').default;

const ROOT = fileURLToPath(new URL('../../resources/js/', import.meta.url));
const BROWSER = new Set(['window', 'document', 'requestAnimationFrame', 'IntersectionObserver', 'MutationObserver', 'undefined']);

const problems = [];
for (const file of readdirSync(ROOT, { recursive: true }).filter((f) => /\.jsx?$/.test(f))) {
    traverse(parse(readFileSync(ROOT + file, 'utf8'), { sourceType: 'module', plugins: ['jsx'] }), {
        Program({ scope }) {
            for (const [name, node] of Object.entries(scope.globals)) {
                if (!(name in globalThis) && !BROWSER.has(name)) {
                    problems.push(`resources/js/${file.replaceAll('\\', '/')}:${node.loc.start.line}: ${name} is used but never imported or declared`);
                }
            }
        },
    });
}

if (problems.length) {
    console.error(problems.join('\n'));
    process.exit(1);
}
console.log('OK: every name used is imported or declared.');
