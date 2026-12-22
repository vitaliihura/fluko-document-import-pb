/**
 * Blocks of a page without a structure: only the places and the sizes of the
 * letters tell what is a heading, a list or a table.
 */
import { joinLines, linesOf } from './text.mjs';

export const BULLET =
    /^\s*([-•◦▪‣●○■□\u2013\u2014·∙*\u2212\uF0B7\uF0A7\uF0D8]|o(?=\s))\s+/u;
export const NUMBER =
    /^\s*((?:\d{1,3}\.)+\d{1,3}\.?|(?:\d{1,3}|\p{L})[.)]|\((?:\d{1,3}|\p{L})\))\s+/u;
/** Only a sign of an item, without its text. */
const SIGN = /^\s*(?:(?:\d+\.)+\d*|[\p{L}\d]+[.)]|[^\p{L}\d])\s*$/u;
const textOf = ({ items }) => items.map(({ text }) => text).join('');

/** A line of a table of contents ends with dots and a number. */
export const CONTENTS = /(?:(?:\.\s?){4,}|(?:\s\.){2,})\s*[\divxlc]+\s*$/i;

/* Titles and numbers that repeat at the edges of pages. */
export function repeated(pages) {
    const seen = new Map();
    const keys = pages.map((page) =>
        page.lines
            .filter(
                ({ y, grid }) =>
                    !grid &&
                    (y < page.bottom + page.height * 0.1 ||
                        y > page.bottom + page.height * 0.9)
            )
            .map((line) => [
                line,
                `${line.text.replace(/[\divxlc]+/gi, '#').trim()}|${Math.round(line.y / 6)}`,
            ])
    );

    keys.flat().forEach(([, key]) => seen.set(key, (seen.get(key) ?? 0) + 1));

    // Even and odd pages often have different ones.
    const least = Math.max(3, pages.length / 5);

    return new Set(
        keys
            .flat()
            .filter(
                ([line, key]) =>
                    seen.get(key) >= least || /^\s*\d+\s*$/.test(line.text)
            )
            .map(([line]) => line)
    );
}

/*
 * Pieces of a line with a wide gap between them are cells. A narrow gap is
 * enough where a cell of another row begins.
 */
function cellsOf(line, starts = []) {
    const cells = [];

    line.items.forEach((item) => {
        const last = cells.at(-1);

        if (item.text.trim() === '') {
            last?.items.push(item);

            return;
        }

        const gap = last ? item.x - last.right : Infinity;
        const isStart =
            gap > line.size * 0.4 &&
            starts.some((start) => Math.abs(start - item.x) < line.size * 0.3);

        if (gap < line.size * 0.8 && !isStart) {
            last.items.push(item);
            last.right = Math.max(last.right, item.x + item.width);
        } else {
            cells.push({
                items: [item],
                left: item.x,
                right: item.x + item.width,
            });
        }
    });

    return cells;
}

const isCellRight = (line, edge) =>
    line && !line.grid && line.left > edge && cellsOf(line).length > 0;

/*
 * Files often keep a text cell by cell. Then a row with a long first cell is
 * several lines down and one line up again, to the right.
 */
function rowAt(lines, index, edge) {
    const { y, size } = lines[index];
    let next = index + 1;

    // The first cell goes down to the line before the jump up.
    while (
        next < Math.min(index + 5, lines.length) &&
        !lines[next].grid &&
        lines[next].left <= edge &&
        lines[next].y < lines[next - 1].y &&
        lines[next].y > lines[next - 1].y - size * 1.7 &&
        lines[next].size === size &&
        cellsOf(lines[next - 1]).length === 1
    ) {
        next++;
    }

    const bottom = lines[next - 1].y - 1;
    const isUp = (line) =>
        isCellRight(line, edge) && line.y > bottom && line.y < y + size * 4;

    if (!isUp(lines[next])) {
        return index + 1;
    }

    while (isUp(lines[next])) {
        next++;
    }

    return next;
}

/* Cells of a row made of several lines, one under another is one cell. */
function cellsOfRow(lines, starts) {
    const cells = [];

    lines
        .flatMap((line) => cellsOf(line, starts))
        .forEach((cell) => {
            const above = cells.find(
                ({ left, right }) => left < cell.right && right > cell.left
            );

            if (above) {
                above.items.push(...cell.items);
                above.left = Math.min(above.left, cell.left);
                above.right = Math.max(above.right, cell.right);
            } else {
                cells.push(cell);
            }
        });

    return cells.sort((one, two) => one.left - two.left);
}

const MOST_COLUMNS = 12;

/* Which columns a cell stands in: [first, last] or null. */
function placeOf(cell, model, size) {
    const near = (one, two) => Math.abs(one - two) < size * 0.6;
    const same = model.findIndex(
        ({ left, right }) =>
            near(left, cell.left) ||
            near(right, cell.right) ||
            near((left + right) / 2, (cell.left + cell.right) / 2)
    );

    if (same >= 0) {
        return [same, same];
    }

    const under = model.flatMap(({ left, right }, index) =>
        left < cell.right && right > cell.left ? [index] : []
    );

    if (under.length) {
        return [under[0], under.at(-1)];
    }

    // A title over several columns stands in the middle of them.
    for (let from = 0; from < model.length; from++) {
        for (let to = from + 1; to < model.length; to++) {
            if (
                near(
                    (model[from].left + model[to].right) / 2,
                    (cell.left + cell.right) / 2
                )
            ) {
                return [from, to];
            }
        }
    }

    return null;
}

/*
 * A table without lines: rows one under another with the texts starting at the
 * same places. A row without the first cell goes on in the cells above it.
 */
function tableAt(lines, at) {
    if (lines[at].grid) {
        return null;
    }

    const edge = lines[at].left + lines[at].size;

    if (cellsOfRow(lines.slice(at, rowAt(lines, at, edge))).length < 2) {
        return null;
    }

    const found = [];
    let index = at;

    while (index < lines.length) {
        const line = lines[index];

        if (line.grid || CONTENTS.test(line.text)) {
            break;
        }

        const next = rowAt(lines, index, edge);
        const bottom = Math.min(
            ...(found.at(-1)?.lines.map(({ y }) => y) ?? [Infinity])
        );
        const gap = bottom - line.y;

        if (
            gap <= 0 ||
            (found.length && gap > line.size * 3) ||
            (next === index + 1 &&
                line.left < edge &&
                cellsOf(line).length === 1)
        ) {
            break;
        }

        found.push({ lines: lines.slice(index, next), gap, size: line.size });
        index = next;
    }

    const widest = (starts) =>
        found
            .map((row) => cellsOfRow(row.lines, starts))
            .reduce(
                (best, cells) => (cells.length > best.length ? cells : best),
                []
            );
    const starts = widest().map(({ left }) => left);
    const model = widest(starts);
    const [first] = model;

    // A sign of an item with a wide gap after it is not a cell.
    if (!first || (model.length === 2 && SIGN.test(textOf(first)))) {
        return null;
    }

    const rows = [];

    for (const { lines: parts, gap, size } of found) {
        const placed = cellsOfRow(parts, starts).map((cell) => ({
            cell,
            place: placeOf(cell, model, size),
        }));

        // A text over the whole width is what goes after the table.
        if (
            placed.some(
                ({ place }) =>
                    !place || place[1] - place[0] === model.length - 1
            )
        ) {
            break;
        }

        const isNext =
            rows.length > 0 &&
            gap < size * 1.7 &&
            placed.every(({ place }) => place[0] > 0) &&
            placed.length < model.length - 1;
        const row = isNext ? rows.at(-1) : { cells: [], count: 0 };

        placed.forEach(({ cell, place: [from, to] }) => {
            row.cells[from] ??= { items: [], columns: 1 };
            row.cells[from].items.push(...cell.items);
            row.cells[from].columns = Math.max(
                row.cells[from].columns,
                to - from + 1
            );
        });
        row.count += parts.length;

        if (!isNext) {
            rows.push(row);
        }
    }

    const full = rows.filter(
        ({ cells }) =>
            Object.keys(cells).length >= Math.max(2, model.length / 2)
    );

    if (
        model.length > MOST_COLUMNS ||
        rows.length < 3 ||
        full.length < rows.length * 0.7
    ) {
        return null;
    }

    return {
        rows: rows.map(({ cells }) => {
            const line = [];

            for (let column = 0; column < model.length;) {
                const cell = cells[column] ?? { items: [], columns: 1 };

                line.push(cell);
                column += cell.columns;
            }

            return { cells: line };
        }),
        next: at + rows.reduce((sum, { count }) => sum + count, 0),
    };
}

/* One look for tables found by the lines and by the places. */
function tableBlock(rows, lines) {
    return {
        kind: 'table',
        lines,
        rows: rows.map(({ cells }, index) => {
            const shown = cells.flatMap(({ items }) =>
                items.filter(({ text }) => text.trim() !== '')
            );

            return {
                isHead:
                    index === 0 &&
                    shown.length > 0 &&
                    shown.every(({ isBold }) => isBold),
                cells: cells.map((cell) => ({
                    columns: cell.columns ?? 1,
                    rows: cell.rows ?? 1,
                    runs: joinLines(linesOf(cell.items)),
                })),
            };
        }),
    };
}

export function plainBlocks(lines, body) {
    const blocks = [];
    const right = Math.max(0, ...lines.map((line) => line.right ?? 0));
    let open = null;
    const start = (block, line) => {
        open = { ...block, lines: [line] };
        blocks.push(open);
    };

    for (let at = 0; at < lines.length; at++) {
        const line = lines[at];
        const table = line.grid ? null : tableAt(lines, at);

        if (line.grid || table) {
            const next = table?.next ?? at + 1;

            blocks.push(
                tableBlock((table ?? line.grid).rows, lines.slice(at, next))
            );
            at = next - 1;
            open = null;
            continue;
        }

        const last = open?.lines.at(-1);
        const gap = last ? last.y - line.y : 0;
        const bullet = line.text.match(BULLET);
        const number = line.text.match(NUMBER);

        if (CONTENTS.test(line.text)) {
            blocks.push({ kind: 'contents', lines: [line] });
            open = null;
        } else if ((bullet || number) && !isHeading(line, body)) {
            start(
                { kind: 'item', label: (bullet ?? number)[1], left: line.left },
                line
            );
        } else if (
            last &&
            (open.kind !== 'heading') === !isHeading(line, body) &&
            Math.abs(last.size - line.size) < 0.6 &&
            // A new column begins higher than the last one ends.
            (gap < 0 || gap < Math.max(last.size, line.size) * 1.65) &&
            last.isBold === line.isBold &&
            !startsParagraph(open, last, line, right)
        ) {
            open.lines.push(line);
        } else if (isHeading(line, body)) {
            start({ kind: 'heading', size: line.size }, line);
        } else {
            start({ kind: line.isMono ? 'code' : 'paragraph' }, line);
        }
    }

    blocks.forEach((block) => {
        if (block.lines && !block.rows) {
            block.runs = joinLines(
                block.lines,
                block.kind === 'code' ? '\n' : ' '
            );
        }
    });

    return blocks;
}

const isHeading = (line, body) =>
    line.size > body * 1.12 &&
    line.text.trim().length < 200 &&
    /\p{L}/u.test(line.text);

function startsParagraph(open, last, line, right) {
    if (open.kind === 'item') {
        // The text of an item stands to the right of its sign.
        return line.left < open.left + 3 && last.right < right - line.size * 4;
    }

    if (open.kind === 'code') {
        return false;
    }

    const isIndented =
        line.left > open.lines.at(-1).left + line.size * 0.8 &&
        open.lines.length > 1;
    const isShort =
        last.right < right - line.size * 6 && /[.!?:;]\s*$/.test(last.text);

    return isIndented || isShort;
}
