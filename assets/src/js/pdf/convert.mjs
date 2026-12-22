/**
 * Turns a PDF into an archive with Markdown and pictures. The work is done in
 * the browser, so the size of the file is no load for the server.
 */
import { readPage } from './page.mjs';
import { gridsOf, sortOut } from './grid.mjs';
import { marksOf, taggedBlocks } from './tagged.mjs';
import { BULLET, CONTENTS, NUMBER, plainBlocks, repeated } from './plain.mjs';
import { toMarkdown } from './markdown.mjs';
import { commonSize, cutFormulas, linesOf, mergeRuns, plain } from './text.mjs';
import { crc32 } from './zip.mjs';

/** A scan often has a number or a stamp typed over the picture. */
const LETTERS_PER_PAGE = 20;

/* The structure is trusted when it knows about almost all of the text. */
function isTagged(page) {
    const marks = marksOf(page.tree);
    const letters = (items) =>
        items.reduce((sum, { text }) => sum + text.trim().length, 0);

    return (
        marks.size > 0 &&
        letters(page.items.filter(({ mark }) => marks.has(mark))) >
            letters(page.items) * 0.8
    );
}

async function outlineOf(pdf, resolve) {
    const entries = [];
    const walk = async (items, level) => {
        for (const { title, dest, items: inner } of items) {
            entries.push({
                title: title.replace(/\s+/g, ' ').trim(),
                level,
                target: dest ? await resolve(dest) : null,
            });
            await walk(inner, level + 1);
        }
    };

    await walk((await pdf.getOutline()) ?? [], 1);

    return entries;
}

/** A sign of a note: a small number or a star. */
const NOTE = /^(?:\d{1,3}|[*\u2020\u2021])$/;

/* Notes at the bottom of a page without a structure: the same sign twice. */
function findNotes(blocks) {
    const signs = new Map();

    blocks.forEach((block) => {
        const first = block.runs?.find(({ text }) => text.trim() !== '');
        const key = (run) => `${block.page}:${run.text.trim()}`;

        if (!block.rows && first?.shift === 'sup' && signs.has(key(first))) {
            const sign = signs.get(key(first));

            block.kind = 'note';
            block.id = `p${block.page}s${signs.size}n${first.text.trim().replace(/\D/g, '')}`;
            block.runs = block.runs.filter((run) => run !== first);
            Object.assign(sign, {
                text: ' ',
                note: block.id,
                shift: undefined,
                target: undefined,
            });
            signs.delete(key(first));

            return;
        }

        [block, ...(block.rows ?? []).flatMap(({ cells }) => cells)].forEach(
            ({ runs }) =>
                runs?.forEach((run) => {
                    if (run.shift === 'sup' && NOTE.test(run.text.trim())) {
                        signs.set(key(run), run);
                    }
                })
        );
    });

    // The text goes on over the notes.
    return [
        ...blocks.filter(({ kind }) => kind !== 'note'),
        ...blocks.filter(({ kind }) => kind === 'note'),
    ];
}

const letters = (text) => text.replace(/[^\p{L}\p{N}]/gu, '').toLowerCase();

/* Which paragraphs are headings, when the structure does not say it. */
function findHeadings(blocks, outline, body) {
    const isText = ({ kind }) =>
        ['paragraph', 'heading', 'item'].includes(kind);
    const byText = Map.groupBy(blocks.filter(isText), ({ runs, label }) =>
        letters((label ?? '') + plain(runs))
    );
    // The number of a chapter is often only in one of them.
    const bare = (text) => letters(text.replace(/^\s*[\d.]+\s+/, ''));
    const byBare = Map.groupBy(blocks.filter(isText), ({ runs, label }) =>
        bare(`${label ?? ''} ${plain(runs)}`)
    );
    const named = outline
        .map((entry) => {
            const same =
                byText.get(letters(entry.title)) ??
                byBare.get(bare(entry.title)) ??
                [];
            const [, page] = /^p(\d+)/.exec(entry.target ?? '') ?? [];

            return [
                entry,
                same.find((block) => String(block.page) === page) ?? same[0],
            ];
        })
        .filter(([, block]) => block);

    const marked = blocks.filter(
        ({ kind, level }) => kind === 'heading' && level
    );

    if (
        marked.length &&
        ((marked.length > 1 && marked.length * 1.5 > outline.length) ||
            named.length <= marked.length)
    ) {
        return;
    }

    // The outline is what the author calls a heading.
    if (named.length > 1 && named.length >= outline.length / 2) {
        blocks.forEach((block) => {
            block.kind = block.kind === 'heading' ? 'paragraph' : block.kind;
        });
        named.forEach(([{ level, title }, block]) => {
            block.runs = block.kind === 'item' ? [{ text: title }] : block.runs;
            block.kind = 'heading';
            block.level = Math.min(level, 6);
        });

        return;
    }

    const sizes = [
        ...new Set(
            blocks
                .filter(
                    ({ kind }) => kind === 'heading' || kind === 'paragraph'
                )
                .filter(
                    ({ lines, runs }) =>
                        lines?.[0].size > body * 1.12 &&
                        plain(runs).length < 200
                )
                .map(({ lines }) => Math.round(lines[0].size))
        ),
    ].sort((a, b) => b - a);

    blocks.forEach((block) => {
        const level = sizes.indexOf(Math.round(block.lines?.[0].size)) + 1;

        if (['heading', 'paragraph'].includes(block.kind) && !block.isNote) {
            const isLarge = level > 0 && plain(block.runs).length < 200;

            block.kind = isLarge ? 'heading' : 'paragraph';
            block.level = isLarge ? Math.min(level, 6) : undefined;
        }
    });
}

/* A text that goes on: on the next page or in the same line. */
function joinParts(blocks) {
    const joined = [];

    blocks.forEach((block) => {
        const last = joined.at(-1);
        const isText = (one) =>
            ['paragraph', 'item'].includes(one?.kind) && one.lines?.length;
        const isNext =
            isText(last) && isText(block) && block.kind === 'paragraph';
        const isSameLine =
            isNext &&
            last.page === block.page &&
            Math.abs(last.lines.at(-1).y - block.lines[0].y) < 1 &&
            block.lines[0].left >= last.lines.at(-1).right - 2;
        const isBroken =
            isNext &&
            last.page + 1 === block.page &&
            Math.abs(last.lines[0].size - block.lines[0].size) < 0.6 &&
            /[\p{L}\p{N},-]\s*$/u.test(plain(last.runs)) &&
            /^\p{Ll}/u.test(plain(block.runs));

        if (isSameLine || isBroken) {
            last.runs = mergeRuns([
                ...last.runs,
                ...(isBroken ? [{ text: ' ' }] : []),
                ...block.runs,
            ]);
            last.lines = [...last.lines, ...block.lines];
            last.page = block.page;
        } else if (
            last?.kind === 'table' &&
            block.kind === 'table' &&
            last.page + 1 === block.page &&
            last.rows[0].cells.length === block.rows[0].cells.length
        ) {
            const head = (row) =>
                row.cells.map(({ runs }) => plain(runs)).join('|');
            // Word repeats the names of the columns on every page.
            const isRepeated =
                block.rows[0].isHead ||
                head(block.rows[0]) === head(last.rows[0]);

            last.rows.push(...block.rows.slice(isRepeated ? 1 : 0));
            last.page = block.page;
        } else {
            joined.push(block);
        }
    });

    return joined;
}

function setItems(blocks) {
    const lefts = [];

    blocks.forEach((block) => {
        if (block.kind !== 'item') {
            if (block.kind === 'heading') {
                lefts.length = 0;
            }

            return;
        }

        if (block.depth === undefined) {
            // The depth is known only by the place of the sign.
            while (lefts.length && lefts.at(-1) > block.left + 3) {
                lefts.pop();
            }

            if (!lefts.length || lefts.at(-1) < block.left - 3) {
                lefts.push(block.left);
            }

            block.depth = lefts.length - 1;
        }

        // The sign may be a part of the text.
        const text = block.runs.map((run) => run.text).join('');
        const match = text.match(BULLET) ?? text.match(NUMBER);

        if (match && (block.label === '' || block.label === match[1])) {
            let rest = match[0].length;

            block.label = match[1];
            block.runs = block.runs
                .map((run) => {
                    const cut = Math.min(rest, run.text.length);
                    rest -= cut;

                    return { ...run, text: run.text.slice(cut) };
                })
                .filter((run) => run.text !== '' || run.note);
        }

        block.isBullet = block.label === '' || BULLET.test(block.label + ' ');
    });
}

/* Every piece of text, in cells of tables too. */
const runsOf = (blocks) =>
    blocks.flatMap((block) => [
        ...(block.runs ?? []),
        ...(block.rows ?? []).flatMap(({ cells }) =>
            cells.flatMap(({ runs }) => runs)
        ),
    ]);

/*
 * Places links lead to: the block that stands right under the point. They are
 * named by the text, so a new version of a file keeps the names.
 */
function setAnchors(blocks, targets) {
    const names = new Map();
    const used = new Map();

    targets.forEach((target) => {
        const [, page, y] = target.match(/^p(\d+)y(-?\d+)$/);
        const after = blocks.filter(
            (block) =>
                block.firstPage === Number(page) && block.top !== undefined
        );
        const block =
            after.find(({ top }) => top <= Number(y) + 2) ??
            after.at(-1) ??
            blocks.find(({ firstPage }) => firstPage >= Number(page));

        if (!block) {
            return;
        }

        if (!block.anchors) {
            const words = plain(block.runs ?? [])
                .toLowerCase()
                .match(/[\p{L}\p{N}]+/gu);
            const name = (words ?? [block.kind]).slice(0, 6).join('-');
            const count = (used.get(name) ?? 0) + 1;

            used.set(name, count);
            block.anchors = [count > 1 ? `${name}-${count}` : name];
        }

        names.set(target, block.anchors[0]);
    });

    runsOf(blocks).forEach((run) => {
        if (run.target) {
            run.target = names.get(run.target);
        }
    });
}

/* The contents of the site are made of its pages. */
function dropContents(blocks) {
    const isContents = (block) =>
        block?.kind === 'contents' ||
        (['paragraph', 'item'].includes(block?.kind) &&
            (CONTENTS.test(plain(block.runs)) ||
                (/\s\d+$/.test(plain(block.runs)) &&
                    block.runs.every(
                        ({ target, text }) => target || !text.trim()
                    ))));
    const marked = blocks.map(isContents);

    return blocks.filter((block, index) => {
        const isTitle =
            marked[index + 1] &&
            marked[index + 2] &&
            !marked[index] &&
            ['heading', 'paragraph', 'title'].includes(block.kind) &&
            plain(block.runs).length < 40;

        return !marked[index] && !isTitle;
    });
}

/*
 * encode gets { width, height } of a picture with its bitmap or data and
 * resolves to { type, bytes }, onProgress gets a share from 0 to 1. Resolves
 * to files of an archive: { name, bytes }.
 */
export async function convert(pdf, { OPS, encode, onProgress }) {
    const pageNumbers = new Map();
    const targets = new Set();
    const resolve = async (dest) => {
        const place =
            typeof dest === 'string' ? await pdf.getDestination(dest) : dest;

        if (!Array.isArray(place)) {
            return null;
        }

        const key = JSON.stringify(place[0]);

        if (!pageNumbers.has(key)) {
            pageNumbers.set(
                key,
                Number.isInteger(place[0])
                    ? place[0] + 1
                    : await pdf.getPageIndex(place[0]).then(
                          (index) => index + 1,
                          () => 0
                      )
            );
        }

        const top = {
            XYZ: place[3],
            FitH: place[2],
            FitBH: place[2],
            FitR: place[5],
        }[place[1]?.name];

        return pageNumbers.get(key) > 0
            ? `p${pageNumbers.get(key)}y${Math.round(top ?? 99999)}`
            : null;
    };
    const pages = [];
    const files = new Map();
    const names = new Map();

    const save = async (page, source) => {
        const data =
            typeof source === 'string'
                ? await new Promise((done) =>
                      (source.startsWith('g_')
                          ? page.commonObjs
                          : page.objs
                      ).get(source, done)
                  )
                : source;
        const picture = data ? await encode(data) : null;

        if (!picture) {
            return null;
        }

        const name = `images/${crc32(picture.bytes).toString(16)}-${picture.bytes.length}.${picture.type}`;
        files.set(name, picture.bytes);

        return name;
    };

    for (let number = 1; number <= pdf.numPages; number++) {
        const page = await pdf.getPage(number);
        const read = await readPage(page, OPS, resolve);

        for (const picture of read.pictures) {
            const key =
                typeof picture.source === 'string' &&
                picture.source.startsWith('g_')
                    ? picture.source
                    : `${number}:${picture.source}`;

            if (!names.has(key) || typeof picture.source !== 'string') {
                names.set(key, await save(page, picture.source));
            }

            picture.name = names.get(key);
        }

        read.items.forEach(({ target }) => target && targets.add(target));
        pages.push(read);
        page.cleanup();
        onProgress(number / pdf.numPages);
    }

    const total = pages.reduce(
        (sum, { items }) =>
            sum + items.reduce((all, { text }) => all + text.trim().length, 0),
        0
    );

    if (total < LETTERS_PER_PAGE * pages.length) {
        throw Object.assign(new Error('No text'), { code: 'scan' });
    }

    const body = commonSize(pages.flatMap(({ items }) => items));
    const untagged = pages.filter((page) => !isTagged(page));

    untagged.forEach((page) => {
        page.lines = sortOut(
            cutFormulas(page.items),
            gridsOf(page.rules)
        ).flatMap(({ items, grid }) =>
            grid ? [{ grid, y: grid.top }] : linesOf(items)
        );
    });

    const decoration = repeated(untagged);
    const outline = await outlineOf(pdf, resolve);
    let blocks = pages.flatMap((page) => {
        const found = page.lines
            ? withPictures(
                  plainBlocks(
                      page.lines.filter((line) => !decoration.has(line)),
                      body
                  ),
                  page.pictures
              )
            : taggedBlocks(page);

        return found.map((block) => ({
            ...block,
            page: page.number,
            firstPage: page.number,
            top: block.lines?.length
                ? block.lines[0].y
                : (block.rows?.[0].cells.find(({ top }) => top)?.top ??
                  topOf(block)),
        }));
    });

    blocks = joinParts(findNotes(dropContents(blocks)));

    // Some programs mark a usual text as a heading.
    blocks.forEach((block) => {
        if (
            block.kind === 'heading' &&
            block.level &&
            (plain(block.runs).length > 250 ||
                (block.lines[0].size <= body * 1.02 &&
                    !block.lines[0].isBold &&
                    block.lines[0].size <= body))
        ) {
            block.kind = 'paragraph';
        }
    });

    findHeadings(blocks, outline, body);

    setItems(blocks);
    setAnchors(blocks, targets);
    blocks.forEach((block) => {
        if (block.kind === 'picture') {
            block.name = block.picture.name ?? 'lost';
            block.alt = block.picture.alt ?? '';
        }
    });

    const title =
        blocks.find(({ kind }) => kind === 'title') ?? titleOf(blocks);
    const kept = blocks.filter((block) => block !== title);

    setLevels(kept);

    const text = toMarkdown(kept);
    const front = title ? `---\ntitle: ${plain(title.runs)}\n---\n\n` : '';
    const used = [...files].filter(([name]) => text.includes(name));

    return [
        { name: 'document.md', bytes: new TextEncoder().encode(front + text) },
        ...used.map(([name, bytes]) => ({ name, bytes })),
    ];
}

/* The levels go one after another from the first one. */
function setLevels(blocks) {
    const open = [];

    blocks.forEach((block) => {
        if (block.kind !== 'heading') {
            return;
        }

        while (open.length && open.at(-1) >= block.level) {
            open.pop();
        }

        open.push(block.level);
        block.level = open.length;
    });
}

/* The first heading is a title when it is larger than all of the others. */
function titleOf(blocks) {
    const [first, ...others] = blocks.filter(({ kind }) => kind === 'heading');
    const size = (block) => block.lines?.[0].size ?? 0;

    return first &&
        others.length &&
        blocks.indexOf(first) < 3 &&
        others.every((other) => size(other) < size(first) * 0.95)
        ? first
        : undefined;
}

const topOf = (block) =>
    block.picture?.y === undefined
        ? undefined
        : block.picture.y + block.picture.height;

/* Pictures of a page without a structure go between the texts by their place. */
function withPictures(blocks, pictures) {
    const result = [...blocks];

    pictures.forEach((picture) => {
        const middle = picture.y + picture.height / 2;
        const index = result.findIndex(
            ({ lines }) => lines?.length && lines[0].y < middle
        );
        const block = { kind: 'picture', picture };

        result.splice(index < 0 ? result.length : index, 0, block);
    });

    return result;
}
