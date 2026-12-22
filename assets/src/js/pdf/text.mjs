/** Joins pieces of text into lines and runs with the same look. */

/** Stands where a word was cut at the end of a line. */
export const CUT = '\uE000';

const LOOK = [
    'isBold',
    'isItalic',
    'isMono',
    'url',
    'target',
    'shift',
    'note',
    'formula',
];
const isSame = (one, two) => LOOK.every((name) => one[name] === two[name]);

/* The size most of the letters have. */
export function commonSize(items) {
    const letters = new Map();

    items.forEach(({ size, text }) => {
        const key = Math.round(size * 2) / 2;
        letters.set(key, (letters.get(key) ?? 0) + text.trim().length);
    });

    return [...letters].reduce(
        (best, entry) => (entry[1] > best[1] ? entry : best),
        [0, 0]
    )[0];
}

/* Small raised text next to a usual one is an index or a sign of a note. */
function shiftOf(item, line) {
    if (item.size > line.size * 0.85) {
        return undefined;
    }

    if (item.y > line.y + line.size * 0.15) {
        return 'sup';
    }

    return item.y < line.y - line.size * 0.05 ? 'sub' : undefined;
}

/* Lines in the order of the file, which is the order of reading. */
export function linesOf(items) {
    const lines = [];

    items.forEach((item) => {
        const line = lines.at(-1);
        const isRaised = line && item.size < line.size * 0.85;
        const isNear =
            line &&
            Math.abs(item.y - line.y) <
                Math.max(line.size, item.size) * (isRaised ? 0.7 : 0.35);

        if (!isNear) {
            if (item.text.trim() !== '') {
                lines.push({ y: item.y, size: item.size, items: [item] });
            }

            return;
        }

        line.items.push(item);

        // The line may begin with a sign of a note.
        if (item.size > line.size * 1.15 && item.text.trim() !== '') {
            line.size = item.size;
            line.y = item.y;
        }
    });

    lines.forEach((line) => {
        const pieces = line.items.filter(({ text }) => text.trim() !== '');

        line.left = Math.min(...pieces.map(({ x }) => x));
        line.right = Math.max(...pieces.map(({ x, width }) => x + width));
        line.text = runsOfLine(line)
            .map(({ text }) => text)
            .join('');
        line.isBold = pieces.every(({ isBold }) => isBold);
        line.isMono = pieces.every(({ isMono }) => isMono);
    });

    return lines;
}

/* Letters of formulas look the same in any font. */
const usual = (text) =>
    text.replace(/[\u{1D400}-\u{1D7FF}]+/gu, (letters) =>
        letters.normalize('NFKC')
    );

/*
 * A formula is drawn piece by piece, and without the places the pieces mean
 * something else. One letter of it in a sentence stays a text.
 */
export function cutFormulas(items) {
    const result = [];
    let formula = [];
    const close = () => {
        const text = formula.map((item) => item.text).join('');

        if (formula.filter((item) => item.text.trim()).length > 2) {
            result.push({
                ...formula[0],
                text,
                formula: text.trim(),
                width: 0,
            });
        } else {
            result.push(...formula);
        }

        formula = [];
    };

    items.forEach((item) => {
        // Indexes of a formula may have a usual font.
        const isInside =
            formula.length > 0 &&
            (item.text.trim() === '' || item.size < formula[0].size * 0.85);

        if (item.isMath || isInside) {
            formula.push(item);
        } else {
            close();
            result.push(item);
        }
    });
    close();

    return result.map((item) => ({ ...item, text: usual(item.text) }));
}

function runsOfLine(line) {
    const runs = [];
    let last = null;

    line.items.forEach((item) => {
        // A wide gap without a space in the file.
        const isGap =
            last &&
            item.x - (last.x + last.width) > line.size * 0.2 &&
            !/\s$/.test(last.text) &&
            !/^\s/.test(item.text);

        runs.push({
            ...item,
            text: (isGap ? ' ' : '') + item.text,
            shift: item.note ? undefined : shiftOf(item, line),
        });
        last = item;
    });

    return runs;
}

export function mergeRuns(runs) {
    const merged = [];

    runs.forEach((run) => {
        const last = merged.at(-1);

        // A space has no look of its own.
        if (
            last &&
            (isSame(last, run) ||
                (run.text.trim() === '' && !run.note && !last.formula))
        ) {
            last.text += run.text;
        } else {
            const kept = { text: run.text };

            LOOK.forEach((name) => {
                if (run[name]) {
                    kept[name] = run[name];
                }
            });
            merged.push(kept);
        }
    });

    return merged;
}

/* A long address goes on in the next line without a space. */
const isAddressCut = (last, next) =>
    /(?:https?:\/\/|www\.)\S*$/.test(last.text) &&
    ((last.url && last.url === next.url) ||
        /[/_=&?-]$/.test(last.text) ||
        /^\s*[^\s.,;:]*[/=&?]/.test(next.text));

/* One paragraph from several lines. */
export function joinLines(lines, glue = ' ') {
    const runs = [];

    lines.forEach((line) => {
        const next = runsOfLine(line);
        const last = runs.at(-1);

        if (last && next.length) {
            if (isAddressCut(last, next[0])) {
                next[0].text = next[0].text.trimStart();
            } else if (
                glue === ' ' &&
                /\p{L}[-\u00AD]\s*$/u.test(last.text) &&
                /^\p{Ll}/u.test(line.text.trim())
            ) {
                last.text = last.text.replace(/[-\u00AD]\s*$/, CUT);
                next[0].text = next[0].text.trimStart();
            } else if (!/\s$/.test(last.text) || glue !== ' ') {
                last.text += glue;
            }
        }

        runs.push(...next);
    });

    return mergeRuns(runs);
}

export const plain = (runs) =>
    runs
        .map(({ text }) => text)
        .join('')
        .replace(/\s+/g, ' ')
        .trim();
