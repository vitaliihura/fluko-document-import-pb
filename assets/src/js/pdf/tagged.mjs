/**
 * Blocks of a page from the structure the program has written into the file.
 * Word, LibreOffice and Google Docs do that, so headings, lists, tables and
 * notes need no guessing.
 */
import { cutFormulas, joinLines, linesOf, plain } from './text.mjs';

const SKIPPED = new Set(['TOC', 'TOCI', 'Index', 'Artifact']);
const NOTES = new Set(['Note', 'FENote']);
const BLOCKS = new Set([
    'P',
    'L',
    'Table',
    'Figure',
    'Caption',
    'BlockQuote',
    'Code',
    'Formula',
    'Title',
    'H',
    'Sect',
    'Div',
    'Part',
    'Art',
    'Document',
    ...[1, 2, 3, 4, 5, 6].map((level) => 'H' + level),
]);

const childrenOf = (node) => node.children ?? [];
const hasBlocks = (node) =>
    childrenOf(node).some(
        (child) => child.role && (BLOCKS.has(child.role) || hasBlocks(child))
    );

/* Everything the structure knows about, to tell if it can be trusted. */
export function marksOf(tree) {
    const marks = new Set();
    const walk = (node) => {
        if (node.type === 'content') {
            marks.add(node.id);
        }

        childrenOf(node).forEach(walk);
    };

    if (tree) {
        walk(tree);
    }

    return marks;
}

export function taggedBlocks(page) {
    const texts = Map.groupBy(page.items, ({ mark }) => mark);
    const pictures = Map.groupBy(page.pictures, ({ mark }) => mark);
    const blocks = [];
    let notes = 0;

    /* Text of a node with what stands inside of it, but is not its text. */
    const collect = (node, isCell = false) => {
        const found = { items: [], pictures: [], inner: [] };
        const walk = (child) => {
            if (child.type === 'content') {
                found.items.push(...(texts.get(child.id) ?? []));
                found.pictures.push(...(pictures.get(child.id) ?? []));
            } else if (NOTES.has(child.role)) {
                found.items.push(...note(child, found.items));
            } else if (
                !isCell &&
                (child.role === 'L' || child.role === 'Table')
            ) {
                found.inner.push(child);
            } else if (child.role === 'Figure') {
                found.pictures.push(...figure(child));
            } else if (child.role && !SKIPPED.has(child.role)) {
                childrenOf(child).forEach(walk);
            }
        };

        childrenOf(node).forEach(walk);
        found.items = cutFormulas(found.items);

        return found;
    };

    const figure = (node) => {
        const inside = [];
        const walk = (child) => {
            if (child.type === 'content') {
                inside.push(...(pictures.get(child.id) ?? []));
            }

            childrenOf(child).forEach(walk);
        };

        walk(node);

        // A drawing has no picture inside, it leaves a mark in the text.
        return (inside.length ? inside : [{ source: null }]).map((picture) => ({
            ...picture,
            alt: node.alt ?? '',
        }));
    };

    /* A note stands in the text right after its sign. */
    const note = (node, before) => {
        const { items } = collect(node, true);
        const sign = items.find(({ text }) => text.trim() !== '');

        if (!sign) {
            return [];
        }

        const name = sign.text.trim();
        const isSign = name.length <= 3;
        const last = before.findLast(({ text }) => text.trim() !== '');
        const id = `p${page.number}n${++notes}`;

        if (isSign && last?.text.trim() === name) {
            before.splice(before.lastIndexOf(last), 1);
        }

        blocks.push({
            kind: 'note',
            id,
            runs: joinLines(
                linesOf(isSign ? items.filter((item) => item !== sign) : items)
            ),
        });

        return [
            {
                ...sign,
                text: ' ',
                note: id,
                size: last?.size ?? sign.size,
                x: last ? last.x + last.width : sign.x,
                y: last?.y ?? sign.y,
                width: 0,
            },
        ];
    };

    const push = (block, { items, pictures: images, inner }, depth) => {
        const lines = linesOf(items);

        if (lines.length) {
            blocks.push({
                ...block,
                runs: joinLines(lines, block.kind === 'code' ? '\n' : ' '),
                lines,
            });
        }

        images.forEach((picture) => blocks.push({ kind: 'picture', picture }));
        inner.forEach((child) => walkBlock(child, depth));
    };

    const list = (node, depth) =>
        childrenOf(node).forEach((item) => {
            if (item.role === 'L') {
                list(item, depth + 1);
            } else if (item.role !== 'LI') {
                walkBlock(item, depth);
            } else {
                const label = childrenOf(item).filter(
                    ({ role }) => role === 'Lbl'
                );
                const rest = {
                    children: childrenOf(item).filter(
                        ({ role }) => role !== 'Lbl'
                    ),
                };

                push(
                    {
                        kind: 'item',
                        depth,
                        label: plain(collect({ children: label }, true).items),
                    },
                    collect(rest),
                    depth + 1
                );
            }
        });

    const table = (node) => {
        const rows = [];
        const walk = (child, isHead) => {
            if (child.role === 'TR') {
                const cells = childrenOf(child).filter(({ role }) =>
                    ['TH', 'TD'].includes(role)
                );

                rows.push({
                    isHead: isHead || cells.every(({ role }) => role === 'TH'),
                    cells: cells.map((cell) => {
                        const parts = childrenOf(cell).some(({ role }) =>
                            BLOCKS.has(role)
                        )
                            ? childrenOf(cell)
                            : [cell];
                        const items = [];
                        const runs = parts.flatMap((part) => {
                            const found = collect({ children: [part] }, true);
                            const joined = joinLines(linesOf(found.items));

                            items.push(...found.items);

                            return joined.length &&
                                items.length > found.items.length
                                ? [{ text: '\n' }, ...joined]
                                : joined;
                        });
                        const shown = items.filter(({ text }) => text.trim());

                        return {
                            runs,
                            left: Math.min(...shown.map(({ x }) => x)),
                            right: Math.max(
                                ...shown.map(({ x, width }) => x + width)
                            ),
                        };
                    }),
                });
            } else {
                childrenOf(child).forEach((part) =>
                    walk(part, isHead || child.role === 'THead')
                );
            }
        };

        walk(node, false);

        // A table that goes over pages is often filled up with empty rows.
        const shown = rows.filter(({ cells }) =>
            cells.some(({ runs }) => plain(runs) !== '')
        );

        if (shown.length) {
            blocks.push({ kind: 'table', rows: shown });
        }
    };

    const walkBlock = (node, depth = 0) => {
        const { role } = node;

        if (SKIPPED.has(role)) {
            if (role !== 'Artifact') {
                blocks.push({ kind: 'contents' });
            }
        } else if (node.type === 'content') {
            push({ kind: 'paragraph' }, collect({ children: [node] }), depth);
        } else if (/^H[1-6]?$/.test(role)) {
            push(
                { kind: 'heading', level: Number(role[1] ?? 1) },
                collect(node),
                depth
            );
        } else if (role === 'L') {
            list(node, depth);
        } else if (role === 'Table') {
            table(node);
        } else if (role === 'Figure') {
            figure(node).forEach((picture) =>
                blocks.push({ kind: 'picture', picture })
            );
        } else if (role === 'Formula') {
            blocks.push({
                kind: 'picture',
                picture: { source: null, alt: node.alt ?? '' },
            });
        } else if (NOTES.has(role)) {
            push({ kind: 'paragraph' }, collect(node), depth);
        } else if (role !== 'P' && role !== 'Caption' && hasBlocks(node)) {
            childrenOf(node).forEach((child) => walkBlock(child, depth));
        } else {
            push(
                {
                    kind:
                        { Code: 'code', BlockQuote: 'quote', Title: 'title' }[
                            role
                        ] ?? 'paragraph',
                },
                collect(node),
                depth
            );
        }
    };

    walkBlock(page.tree);

    return blocks;
}
