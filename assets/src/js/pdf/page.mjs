/**
 * Reads one page of a PDF: pieces of text with their font and place, pictures
 * and links. Coordinates are those of PDF, zero is at the bottom.
 */
import { rulesOf } from './grid.mjs';

const multiply = (a, b) => [
    a[0] * b[0] + a[2] * b[1],
    a[1] * b[0] + a[3] * b[1],
    a[0] * b[2] + a[2] * b[3],
    a[1] * b[2] + a[3] * b[3],
    a[0] * b[4] + a[2] * b[5] + a[4],
    a[1] * b[4] + a[3] * b[5] + a[5],
];

/** Smaller pictures are bullets and lines. */
const SMALLEST = 24;

function fontOf(page, name, cache) {
    if (!cache.has(name)) {
        let font = null;

        try {
            font = page.commonObjs.get(name);
        } catch {
            // Without a font the text is still a text.
        }

        const title = font?.name ?? '';

        cache.set(name, {
            isBold: font?.bold || /bold|black|heavy|semibd|demi/i.test(title),
            isItalic: font?.italic || /italic|oblique/i.test(title),
            isMath: /math/i.test(title),
            isMono:
                font?.isMonospace ||
                /mono|courier|consol|menlo|typewriter|cmtt/i.test(title),
        });
    }

    return cache.get(name);
}

/* Marked content of a page: which element of the structure a piece is in. */
function markReader() {
    const stack = [];

    return {
        begin: (id, tag) => stack.push({ id, tag }),
        end: () => stack.pop(),
        id: () => stack.findLast((mark) => mark.id !== null)?.id ?? null,
        // Page numbers, running titles and other decoration.
        isArtifact: () => stack.some((mark) => mark.tag === 'Artifact'),
    };
}

function readText(content, fonts) {
    const items = [];
    const marks = markReader();

    content.items.forEach((item) => {
        if (item.type === 'beginMarkedContentProps') {
            marks.begin(item.id ?? null, item.tag);
        } else if (item.type === 'beginMarkedContent') {
            marks.begin(null, item.tag);
        } else if (item.type === 'endMarkedContent') {
            marks.end();
        } else if (item.str !== '' && !marks.isArtifact()) {
            const [a, b, c, d, x, y] = item.transform;

            // Text turned on its side is a stamp or a label of a picture.
            if (Math.abs(b) <= Math.abs(a)) {
                items.push({
                    text: item.str,
                    x,
                    y,
                    width: item.width,
                    size: Math.hypot(c, d),
                    isRtl: item.dir === 'rtl',
                    mark: marks.id(),
                    ...fonts(item.fontName),
                });
            }
        }
    });

    return items;
}

function readDrawing(list, OPS, pageMark) {
    const pictures = [];
    const rules = [];
    const strokes = [
        OPS.stroke,
        OPS.closeStroke,
        OPS.fillStroke,
        OPS.eoFillStroke,
        OPS.closeFillStroke,
        OPS.closeEOFillStroke,
    ];
    const marks = markReader();
    const stack = [];
    let matrix = [1, 0, 0, 1, 0, 0];

    list.fnArray.forEach((operation, index) => {
        const args = list.argsArray[index];

        switch (operation) {
            case OPS.save:
                stack.push(matrix);
                break;
            case OPS.restore:
                matrix = stack.pop() ?? matrix;
                break;
            case OPS.transform:
                matrix = multiply(matrix, args);
                break;
            case OPS.paintFormXObjectBegin:
                stack.push(matrix);
                matrix = args[0] ? multiply(matrix, args[0]) : matrix;
                break;
            case OPS.paintFormXObjectEnd:
                matrix = stack.pop() ?? matrix;
                break;
            case OPS.beginMarkedContentProps:
                marks.begin(
                    Number.isInteger(args[1]) ? pageMark(args[1]) : null,
                    args[0]
                );
                break;
            case OPS.beginMarkedContent:
                marks.begin(null, args[0]);
                break;
            case OPS.endMarkedContent:
                marks.end();
                break;
            case OPS.constructPath: {
                const [kind, [path]] = args;
                const [a, b, c, d, e, f] = matrix;

                // A path that is not painted only cuts what is painted next.
                if (path && kind !== OPS.endPath) {
                    rules.push(
                        ...rulesOf(path, strokes.includes(kind), (x, y) => [
                            a * x + c * y + e,
                            b * x + d * y + f,
                        ])
                    );
                }

                break;
            }
            case OPS.paintImageXObject:
            case OPS.paintInlineImageXObject: {
                const width = Math.hypot(matrix[0], matrix[1]);
                const height = Math.hypot(matrix[2], matrix[3]);

                if (
                    Math.min(width, height) >= SMALLEST &&
                    !marks.isArtifact()
                ) {
                    pictures.push({
                        source: args[0],
                        x: Math.min(matrix[4], matrix[4] + matrix[0]),
                        y: Math.min(matrix[5], matrix[5] + matrix[3]),
                        width,
                        height,
                        mark: marks.id(),
                    });
                }

                break;
            }
        }
    });

    return { pictures, rules };
}

const isWord = (letter) => /[\p{L}\p{N}]/u.test(letter);

/* A link covers a rectangle, so a piece of text may be only partly under it. */
export function addLinks(items, links) {
    return items.flatMap((item) => {
        const middle = item.y + item.size * 0.3;
        const link = links.find(
            ({ rect }) =>
                middle > rect[1] &&
                middle < rect[3] &&
                // The rectangle often touches the comma after the link.
                Math.min(item.x + item.width, rect[2]) -
                    Math.max(item.x, rect[0]) >
                    Math.min(item.width, item.size) * 0.5
        );

        if (!link || !/[\p{L}\p{N}]/u.test(item.text)) {
            return [item];
        }

        const place = (x) =>
            Math.round(((x - item.x) / (item.width || 1)) * item.text.length);
        // The letters have different widths, the edge of a word is meant.
        const edge = (at) => {
            for (let step = 0; step <= 3; step++) {
                for (const near of [at - step, at + step]) {
                    if (
                        near <= 0 ||
                        near >= item.text.length ||
                        isWord(item.text[near - 1]) !== isWord(item.text[near])
                    ) {
                        return Math.max(0, Math.min(item.text.length, near));
                    }
                }
            }

            return at;
        };
        const from = edge(place(link.rect[0]));
        const to = Math.max(from, edge(place(link.rect[2])));
        const part = (start, end) => ({
            ...item,
            text: item.text.slice(start, end),
            x: item.x + (item.width * start) / item.text.length,
            width: (item.width * (end - start)) / item.text.length,
        });

        // There may be more links in the same piece.
        const others = links.filter((other) => other !== link);
        const isFull = ({ text }) => text !== '';

        return [
            ...addLinks([part(0, from)].filter(isFull), others),
            { ...part(from, to), url: link.url, target: link.target },
            ...addLinks([part(to, item.text.length)].filter(isFull), others),
        ].filter(isFull);
    });
}

export async function readPage(page, OPS, resolve) {
    // The fonts are known only after the drawing operations are read.
    const list = await page.getOperatorList();
    const [content, annotations, tree] = await Promise.all([
        page.getTextContent({ includeMarkedContent: true }),
        page.getAnnotations(),
        page.getStructTree(),
    ]);
    const cache = new Map();
    const links = [];

    for (const { subtype, url, dest, rect } of annotations) {
        const target = subtype === 'Link' && dest ? await resolve(dest) : null;

        if (subtype === 'Link' && (url || target)) {
            links.push({ rect, url, target });
        }
    }

    const prefix = /^(.*_mc)\d+$/;
    const known = content.items.find((item) => prefix.test(item.id ?? ''));
    const start = known ? known.id.match(prefix)[1] : `p${page.ref?.num}R_mc`;
    const [left, bottom, right, top] = page.view;

    return {
        number: page.pageNumber,
        left,
        bottom,
        width: right - left,
        height: top - bottom,
        tree,
        items: addLinks(
            readText(content, (name) => fontOf(page, name, cache)),
            links
        ),
        ...readDrawing(list, OPS, (id) => start + id),
    };
}
