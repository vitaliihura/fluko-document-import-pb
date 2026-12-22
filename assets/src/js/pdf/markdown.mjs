/** Writes blocks as Markdown, which the server knows how to read. */
import { CUT, plain } from './text.mjs';

/* Signs that mean something in Markdown. An underscore inside a word does not. */
const escape = (text) =>
    text
        .replace(/[\\`*[\]<>~$&#|]/g, '\\$&')
        .replace(/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/gu, '\\_');
const escapeStart = (text) =>
    text.replace(/^(\s*)([-+=]|\d+(?=[.)]))/, (match, space, sign) =>
        /\d/.test(sign) ? match + '\\' : `${space}\\${sign}`
    );

/* A word cut at the end of a line: with or without the hyphen, as elsewhere. */
function healer(blocks) {
    const words = new Set();

    blocks.forEach((block) =>
        [block, ...(block.rows ?? []).flatMap(({ cells }) => cells)].forEach(
            ({ runs }) =>
                (
                    plain(runs ?? []).match(/[\p{L}\p{N}-]+(?!\uE000)/gu) ?? []
                ).forEach((word) => words.add(word.toLowerCase()))
        )
    );

    return (text) =>
        text
            .replace(
                new RegExp(`([\\p{L}\\p{N}-]+)${CUT}([\\p{L}\\p{N}-]+)`, 'gu'),
                (match, start, end) =>
                    !words.has((start + end).toLowerCase()) &&
                    words.has(`${start}-${end}`.toLowerCase())
                        ? `${start}-${end}`
                        : start + end
            )
            .replaceAll(CUT, '');
}

function inline(runs, { withBold = true } = {}) {
    return runs
        .map((run) => {
            if (run.note) {
                return `[^${run.note}]`;
            }

            if (run.formula) {
                return `$$${run.formula.replace(/[$\n]/g, ' ')}$$ `;
            }

            const [, before, body, after] = run.text
                .replace(/[^\S\n]+/g, ' ')
                .match(/^(\s*)([\s\S]*?)(\s*)$/);
            const outer = (space) => space.replaceAll('\n', '<br>');

            if (body === '') {
                return outer(before + after);
            }

            // The name of a link made from its address stays readable for the parser.
            let text = body
                .split('\n')
                .map((line) =>
                    run.isMono ? '`` ' + line + ' ``' : escape(line)
                )
                .join('<br>');

            text = run.isItalic && !run.isMono ? `<em>${text}</em>` : text;
            text = run.isBold && withBold ? `<strong>${text}</strong>` : text;
            text = run.shift ? `<${run.shift}>${text}</${run.shift}>` : text;

            if (run.url || run.target) {
                text = `[${text}](<${run.url ?? '#' + run.target}>)`;
            }

            return outer(before) + text + outer(after);
        })
        .join('');
}

const attribute = (text) => text.replace(/[\s[\]\\]+/g, ' ').trim();

/*
 * The structure does not say which cells are merged. A row with fewer cells
 * than the others is laid out by the places of its texts: every cell takes
 * the columns it stands over, a column left over belongs to the cell above.
 */
function layOut(cells, columns) {
    const width = columns.length;
    const best = new Map();
    const cost = (cell, from, to) => {
        const { left } = columns[from];
        const { right } = columns[to];

        if (![cell.left, left, right].every(Number.isFinite)) {
            return 0;
        }

        return (
            Math.min(
                Math.abs(cell.left - left),
                Math.abs(cell.right - right),
                Math.abs((cell.left + cell.right) / 2 - (left + right) / 2)
            ) +
            to -
            from
        );
    };
    const solve = (index, from) => {
        const key = index * 1000 + from;

        if (best.has(key)) {
            return best.get(key);
        }

        let result = { cost: Infinity, spans: [] };

        if (index === cells.length) {
            result = { cost: (width - from) * 5, spans: [] };
        } else {
            for (let start = from; start < width; start++) {
                for (let to = start; to < width; to++) {
                    const rest = solve(index + 1, to + 1);
                    const sum =
                        (start - from) * 5 +
                        cost(cells[index], start, to) +
                        rest.cost;

                    if (sum < result.cost) {
                        result = {
                            cost: sum,
                            spans: [[start, to], ...rest.spans],
                        };
                    }
                }
            }
        }

        best.set(key, result);

        return result;
    };

    return solve(0, 0).spans;
}

/** A wider table is a drawing made of cells, there is nothing to guess. */
const WIDEST = 24;

const tableOf = (lines) => `<table>\n${lines.join('\n')}\n</table>`;

function rowOf(cells) {
    const attributes = (made) =>
        (made.columns > 1 ? ` colspan="${made.columns}"` : '') +
        (made.rows > 1 ? ` rowspan="${made.rows}"` : '');
    const html = cells.map((made) => {
        const tag = made.isHead ? 'th' : 'td';
        const text = inline(made.runs, { withBold: !made.isHead });

        return `<${tag}${attributes(made)}>${text.trim()}</${tag}>`;
    });

    return `<tr>${html.join('')}</tr>`;
}

function table(rows) {
    // The lines around the cells have told everything.
    if (rows[0].cells[0]?.columns) {
        return tableOf(
            rows.map(({ isHead, cells }) =>
                rowOf(cells.map((cell) => ({ ...cell, isHead })))
            )
        );
    }

    const width = Math.max(...rows.map(({ cells }) => cells.length));
    const full = rows.filter(({ cells }) => cells.length === width);
    const columns = Array.from({ length: width }, (_, index) => {
        const known = full
            .map(({ cells }) => cells[index])
            .filter(({ left }) => Number.isFinite(left));

        return {
            left: Math.min(...known.map(({ left }) => left)),
            right: Math.max(...known.map(({ right }) => right)),
        };
    });
    const above = [];
    const placed = rows.map(({ isHead, cells }) => {
        const spans =
            cells.length === width || width > WIDEST
                ? cells.map((_, index) => [index, index])
                : layOut(cells, columns);
        const taken = new Set();
        const grown = new Set();
        const line = cells.map((cell, index) => {
            const [from, to] = spans[index];
            const made = {
                runs: cell.runs,
                isHead,
                columns: to - from + 1,
                rows: 1,
            };

            for (let column = from; column <= to; column++) {
                taken.add(column);
                above[column] = made;
            }

            return made;
        });

        columns.forEach((_, column) => {
            const made = above[column];

            if (!taken.has(column) && made && !grown.has(made)) {
                made.rows++;
                grown.add(made);
            }
        });

        return line;
    });

    return tableOf(placed.map(rowOf));
}

/*
 * Every block is { kind, runs, anchors }, names of pictures are set already.
 */
export function toMarkdown(blocks) {
    const heal = healer(blocks);
    const notes = [];
    const parts = [];
    let wasItem = false;
    let depth = 0;

    blocks.forEach((block) => {
        const place = (block.anchors ?? [])
            .map((name) => `<a id="${name}"></a>`)
            .join('');
        const text = block.runs
            ? inline(block.runs, { withBold: block.kind !== 'heading' }).trim()
            : '';
        let part = '';
        let isList = false;

        switch (block.kind) {
            case 'heading':
                part = `${'#'.repeat(block.level)} ${place}${text.replaceAll('<br>', ' ')}`;
                break;
            case 'item': {
                // A list always begins at the edge, deeper it goes step by step.
                depth = wasItem ? Math.min(block.depth, depth + 1) : 0;

                const indent = '    '.repeat(depth);
                const isNumber = /^\d{1,9}[.)]$/.test(block.label);
                // Signs like "a)" or "4.2." are a part of the text: other places refer to them.
                part =
                    isNumber || block.isBullet
                        ? `${indent}${isNumber ? block.label : '-'} ${place}${escapeStart(text)}`
                        : `${indent && wasItem ? indent : ''}${place}${escapeStart(escape(block.label))} ${text}`;
                isList = isNumber || block.isBullet;
                break;
            }
            case 'table':
                part = (place ? place + '\n\n' : '') + table(block.rows);
                break;
            case 'picture':
                part = place + `![${attribute(block.alt)}](<${block.name}>)`;
                part = place ? `${place}\n\n${part.slice(place.length)}` : part;
                break;
            case 'code':
                part =
                    '```\n' +
                    block.runs.map((run) => run.text).join('') +
                    '\n```';
                break;
            case 'quote':
                part = '> ' + place + text;
                break;
            case 'note':
                notes.push(`[^${block.id}]: ${text || '-'}`);
                return;
            default:
                part = place + escapeStart(text);
        }

        // A text with its own sign inside of a list stands apart from the item above.
        parts.push((isList && wasItem ? '\n' : '\n\n') + part);
        wasItem = isList || (wasItem && block.kind === 'item');
    });

    return heal(parts.join('').trim() + '\n\n' + notes.join('\n\n') + '\n');
}
