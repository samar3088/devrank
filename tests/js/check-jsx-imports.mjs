// Fails when a .jsx file renders a component (<Name ...>) that is neither
// imported nor declared in that file. Such a page crashes on load with a
// ReferenceError and shows a blank screen (this is how the reset-password
// page broke). Run: npm run test:jsx
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

// fileURLToPath (not .pathname) so this also works on Windows paths like C:\\...
const ROOT = fileURLToPath(new URL('../../resources/js/', import.meta.url));

function walk(dir) {
    return readdirSync(dir).flatMap((f) => {
        const p = join(dir, f);
        return statSync(p).isDirectory() ? walk(p) : p.endsWith('.jsx') ? [p] : [];
    });
}

function declaredNames(src) {
    const names = new Set();
    // import Default, { A, B as C } from '...'; import * as NS from '...'
    for (const m of src.matchAll(/import\s+([^'"]+?)\s+from\s+['"][^'"]+['"]/g)) {
        const clause = m[1];
        const def = clause.match(/^\s*([A-Za-z_$][\w$]*)/);
        if (def && def[1] !== '{' ) names.add(def[1]);
        const ns = clause.match(/\*\s+as\s+([A-Za-z_$][\w$]*)/);
        if (ns) names.add(ns[1]);
        const braces = clause.match(/\{([^}]*)\}/);
        if (braces) for (const part of braces[1].split(',')) {
            const n = part.trim().split(/\s+as\s+/).pop().trim();
            if (n) names.add(n);
        }
    }
    for (const m of src.matchAll(/(?:function|class)\s+([A-Z][\w$]*)/g)) names.add(m[1]);
    for (const m of src.matchAll(/(?:const|let|var)\s+([A-Z][\w$]*)\s*=/g)) names.add(m[1]);
    // const { A, B } = ... destructuring of components
    for (const m of src.matchAll(/(?:const|let|var)\s+\{([^}]*)\}\s*=/g))
        for (const part of m[1].split(',')) {
            const n = part.trim().split(':').pop().trim();
            if (/^[A-Z]/.test(n)) names.add(n);
        }
    // destructured function params: ({ el, App, props }) => / function f({ A })
    for (const m of src.matchAll(/\(\s*\{([^}]*)\}\s*\)/g))
        for (const part of m[1].split(',')) {
            const n = part.trim().split(':').pop().split('=')[0].trim();
            if (/^[A-Z]/.test(n)) names.add(n);
        }
    // function params like ({ icon: Icon }) or (Component)
    for (const m of src.matchAll(/:\s*([A-Z][\w$]*)\s*[,}]/g)) names.add(m[1]);
    return names;
}

const problems = [];
for (const file of walk(ROOT)) {
    const src = readFileSync(file, 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
    const declared = declaredNames(src);
    const used = new Set([...src.matchAll(/<([A-Z][\w$]*)[\s/>]/g)].map((m) => m[1]));
    for (const name of used) {
        if (!declared.has(name)) problems.push(`resources/js/${relative(ROOT, file).replaceAll('\\', '/')}: <${name}> is used but never imported or declared`);
    }
}

if (problems.length) {
    console.error(problems.join('\n'));
    console.error(`\n${problems.length} undeclared component(s).`);
    process.exit(1);
}
console.log('OK: every rendered component is imported or declared.');
