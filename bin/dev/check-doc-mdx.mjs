#!/usr/bin/env node
// Checks that the docs compile as MDX, the way the documentation builder
// (Docusaurus) compiles every page, .md included: outside code, `<word>` is
// read as a JSX tag and `{…}` as a JavaScript expression.
//
// Checked: doc/**/*.md, doc/**/*.mdx and the comments of the .env variables,
// which become the page _env_variables.md.
//
// Usage: node bin/dev/check-doc-mdx.mjs [file...]
// No argument = doc/ and .env; a file is a .md, a .mdx or a .env*.

import {readFile, readdir} from 'node:fs/promises';
import {basename, dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {compile} from '@mdx-js/mdx';

const rootDir = join(dirname(fileURLToPath(import.meta.url)), '../..');

// The annotations read by configurator/src/Documentation/Parser/EnvParser.php:
// they are not part of the description of a variable
const ENV_ANNOTATIONS = [
    'category',
    'tag',
    'example',
    'allow-empty',
    'deprecated',
    'change-me',
    'type',
    'raw-secret',
    'category-desc',
    'category-title',
];
const ENV_CATEGORY_TEXTS = ['category-desc', 'category-title'];

const files = process.argv.slice(2);
const listed = files.length > 0;
if (!listed) {
    files.push(...(await docFiles()), '.env');
}

const errors = [];
for (const file of files) {
    const name = basename(file);
    const isEnv = name.startsWith('.env');
    if (!isEnv && !/\.mdx?$/.test(name)) {
        console.error(`${file}: expected a .md, a .mdx or a .env* file`);
        process.exit(2);
    }

    const source = await readFile(listed ? file : join(rootDir, file), 'utf8');
    if (!isEnv) {
        const found = await check(
            docusaurusSource(source),
            name.endsWith('.md')
        );
        for (const {line, column, reason} of found) {
            errors.push(`${file}:${line}:${column} ${reason}`);
        }
        continue;
    }

    for (const {line, label, text} of envTexts(source)) {
        for (const {reason} of await check(text, true)) {
            // The places of the message are those of the joined text
            const message = reason.replace(/ \(\d+:\d+-\d+:\d+\)/g, '');
            errors.push(`${file}:${line}:1 ${label}: ${message}`);
        }
    }
}

if (errors.length > 0) {
    console.error(errors.join('\n'));
    console.error(
        `\n${errors.length} error(s): the docs are compiled as MDX, put \`<word>\` and \`{…}\` in backticks, see doc/tech/Development/ci.md`
    );
    process.exit(1);
}

console.log(`${files.length} files compile as MDX`);

async function docFiles() {
    const entries = await readdir(join(rootDir, 'doc'), {recursive: true});

    return entries
        .filter(entry => /\.mdx?$/.test(entry))
        .map(entry => join('doc', entry))
        .sort();
}

// Compiles the source as MDX. A .md page has neither JSX nor import (a page
// with components is a .mdx), hence `strict`: what compiles there but breaks
// or vanishes at render time is an error too.
async function check(source, strict) {
    const found = [];
    const plugins = strict ? [() => tree => visit(tree, found)] : [];

    try {
        await compile(source, {format: 'mdx', remarkPlugins: plugins});
    } catch (error) {
        if (undefined === error.reason) {
            throw error;
        }

        return [
            {
                line: error.line ?? 1,
                column: error.column ?? 1,
                reason: error.reason,
            },
        ];
    }

    return found;
}

function visit(node, found) {
    const reason = jsxReason(node);
    if (reason) {
        found.push({
            line: node.position?.start.line ?? 1,
            column: node.position?.start.column ?? 1,
            reason,
        });
    }

    node.children?.forEach(child => visit(child, found));
}

function jsxReason(node) {
    switch (node.type) {
        case 'mdxTextExpression':
        case 'mdxFlowExpression':
            // `{name}` compiles, then throws a ReferenceError when the page
            // is rendered
            return isComment(node)
                ? null
                : `{${node.value}} is read as a JavaScript expression`;
        case 'mdxjsEsm':
            return 'a line starting with import or export is read as JavaScript';
        case 'mdxJsxTextElement':
        case 'mdxJsxFlowElement':
            if (!node.name) {
                return '<> is read as a JSX fragment';
            }

            return /^[A-Z]|\./.test(node.name)
                ? `<${node.name}> is read as a JSX component (a page with components is a .mdx)`
                : null;
        default:
            return null;
    }
}

function isComment(node) {
    const program = node.data?.estree;

    return (
        /^\s*\/\*[\s\S]*\*\/\s*$/.test(node.value) &&
        (!program || 0 === program.body.length)
    );
}

// What Docusaurus does to a page before compiling it, keeping the line
// numbers: no front matter and, outside code, HTML comments as MDX comments
// and no `{#id}` at the end of a heading (defaults of markdown.mdx1Compat).
function docusaurusSource(source) {
    const lines = source.split('\n');
    let start = 0;

    if (/^---\s*$/.test(lines[0])) {
        const end = lines.findIndex(
            (line, index) => index > 0 && /^---\s*$/.test(line)
        );
        for (let index = 0; index <= end; index++) {
            lines[index] = '';
        }
        start = end + 1;
    }

    const state = {fence: null, comment: false};
    for (let index = start; index < lines.length; index++) {
        lines[index] = docusaurusLine(lines[index], state);
    }

    return lines.join('\n');
}

function docusaurusLine(line, state) {
    if (!state.comment) {
        const fence = /^[\s>]*(`{3,}|~{3,})(.*)$/.exec(line);
        if (state.fence) {
            if (
                fence &&
                fence[1].startsWith(state.fence) &&
                '' === fence[2].trim()
            ) {
                state.fence = null;
            }

            return line;
        }
        if (fence) {
            state.fence = fence[1];

            return line;
        }

        line = line.replace(/^(\s{0,3}#{1,6}\s.*?)\s*\{#[\w-]+\}\s*$/, '$1');
    }

    let converted = '';
    let position = 0;
    while (position < line.length) {
        if (state.comment) {
            const end = line.indexOf('-->', position);
            if (-1 === end) {
                converted += line.slice(position);
                break;
            }
            converted += `${line.slice(position, end)}*/}`;
            position = end + 3;
            state.comment = false;
        } else if ('`' === line[position]) {
            const end = codeSpanEnd(line, position);
            converted += line.slice(position, end);
            position = end;
        } else if (line.startsWith('<!--', position)) {
            converted += '{/*';
            position += 4;
            state.comment = true;
        } else {
            converted += line[position++];
        }
    }

    return converted;
}

// End of the code span opened by the backticks at `start`, or of these
// backticks when the line does not close them
function codeSpanEnd(line, start) {
    const opening = /^`+/.exec(line.slice(start))[0].length;
    const runs = /`+/g;
    runs.lastIndex = start + opening;

    for (let run = runs.exec(line); run; run = runs.exec(line)) {
        if (run[0].length === opening) {
            return run.index + opening;
        }
    }

    return start + opening;
}

// The texts that EnvParser gives to EnvVarDocumentationGenerator: for each
// block of comment lines directly followed by a variable, the lines that are
// not annotations, joined by a space; and the texts of the category
// annotations. Each one is reported at its first line.
function envTexts(source) {
    const texts = [];
    let block = [];

    for (const [index, raw] of [...source.split('\n'), ''].entries()) {
        if (raw.startsWith('#')) {
            block.push({
                line: index + 1,
                text: raw.replace(/^[# ]+|[# ]+$/g, ''),
            });
            continue;
        }

        const description = [];
        for (const {line, text} of block) {
            const [, annotation, value = ''] =
                /^@([a-z-]+)(?:\s+(.*))?$/.exec(text) ?? [];
            if (!ENV_ANNOTATIONS.includes(annotation)) {
                description.push(text);
            } else if (ENV_CATEGORY_TEXTS.includes(annotation)) {
                const [category, ...words] = value.split(' ');
                texts.push({
                    line,
                    label: `@${annotation} ${category}`,
                    text: words.join(' ').trim(),
                });
            }
        }

        const variable = /^([A-Z_][A-Z0-9_]*)(?:=|$)/.exec(raw)?.[1];
        if (variable && description.length > 0) {
            texts.push({
                line: block[0].line,
                label: variable,
                text: description.join(' '),
            });
        }
        block = [];
    }

    return texts;
}
