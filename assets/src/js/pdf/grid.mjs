/** Tables of a page without a structure, by the lines drawn around the cells. */

/** Thicker shapes are backgrounds, not lines. */
const THICKEST = 4;
const NEAR = 4;

/*
 * Straight lines of a path: { isAcross, at, from, to }. The path is a list of
 * numbers: 0 moves to a point, 1 draws a line, 2 and 3 draw curves, 4 closes.
 */
export function rulesOf(path, isStroke, point) {
    const rules = [];
    const add = ([x1, y1], [x2, y2]) => {
        const width = Math.abs(x1 - x2);
        const height = Math.abs(y1 - y2);

        if (height <= THICKEST && width > height * 2) {
            rules.push({
                isAcross: true,
                at: (y1 + y2) / 2,
                from: Math.min(x1, x2),
                to: Math.max(x1, x2),
            });
        } else if (width <= THICKEST && height > width * 2) {
            rules.push({
                isAcross: false,
                at: (x1 + x2) / 2,
                from: Math.min(y1, y2),
                to: Math.max(y1, y2),
            });
        }
    };
    const shapes = [];
    let index = 0;

    while (index < path.length) {
        const command = path[index];
        const size = { 0: 2, 1: 2, 2: 6, 3: 4, 4: 0 }[command];

        if (size === undefined) {
            return [];
        }

        const place = point(path[index + size - 1], path[index + size]);

        if (command === 0) {
            shapes.push([place]);
        } else if (command === 4) {
            shapes.at(-1)?.push(shapes.at(-1)[0]);
        } else {
            shapes.at(-1)?.push(place);
        }

        index += size + 1;
    }

    shapes.forEach((shape) => {
        if (isStroke) {
            shape.slice(1).forEach((end, number) => add(shape[number], end));
        } else {
            const xs = shape.map(([x]) => x);
            const ys = shape.map(([, y]) => y);

            add(
                [Math.min(...xs), Math.min(...ys)],
                [Math.max(...xs), Math.max(...ys)]
            );
        }
    });

    return rules;
}

/* Close numbers are the same line drawn twice. */
function places(numbers) {
    const found = [];

    numbers
        .sort((a, b) => a - b)
        .forEach((number) => {
            if (!found.length || number - found.at(-1) > NEAR) {
                found.push(number);
            }
        });

    return found;
}

const isTouching = (one, two) =>
    one.isAcross === two.isAcross
        ? Math.abs(one.at - two.at) <= NEAR &&
          one.from <= two.to + NEAR &&
          two.from <= one.to + NEAR
        : one.at >= two.from - NEAR &&
          one.at <= two.to + NEAR &&
          two.at >= one.from - NEAR &&
          two.at <= one.to + NEAR;

function groups(rules) {
    const found = [];
    const waiting = new Set(rules);

    waiting.forEach((first) => {
        waiting.delete(first);

        const group = [first];

        for (const rule of group) {
            waiting.forEach((other) => {
                if (isTouching(rule, other)) {
                    waiting.delete(other);
                    group.push(other);
                }
            });
        }

        found.push(group);
    });

    return found;
}

/** A drawing has more lines than any table of a page. */
const MOST = 4000;

export function gridsOf(rules) {
    if (rules.length > MOST) {
        return [];
    }

    return groups(rules).flatMap((group) => {
        const across = group.filter(({ isAcross }) => isAcross);
        const down = group.filter(({ isAcross }) => !isAcross);
        const xs = places(down.map(({ at }) => at));
        const ys = places(across.map(({ at }) => at)).reverse();

        if (xs.length < 3 || ys.length < 3) {
            return [];
        }

        const isDrawn = (list, at, middle) =>
            list.some(
                (rule) =>
                    Math.abs(rule.at - at) <= NEAR &&
                    rule.from <= middle &&
                    rule.to >= middle
            );
        const middle = (list, index) => (list[index] + list[index + 1]) / 2;
        const taken = new Set();
        const rows = [];

        for (let row = 0; row < ys.length - 1; row++) {
            const cells = [];

            for (let column = 0; column < xs.length - 1; column++) {
                if (taken.has(`${row}:${column}`)) {
                    continue;
                }

                let columns = 1;
                let height = 1;

                while (
                    column + columns < xs.length - 1 &&
                    !isDrawn(down, xs[column + columns], middle(ys, row))
                ) {
                    columns++;
                }

                while (
                    row + height < ys.length - 1 &&
                    !isDrawn(across, ys[row + height], middle(xs, column))
                ) {
                    height++;
                }

                for (let y = row; y < row + height; y++) {
                    for (let x = column; x < column + columns; x++) {
                        taken.add(`${y}:${x}`);
                    }
                }

                cells.push({
                    columns,
                    rows: height,
                    left: xs[column],
                    right: xs[column + columns],
                    top: ys[row],
                    bottom: ys[row + height],
                    items: [],
                });
            }

            rows.push({ cells });
        }

        return [
            {
                rows,
                left: xs[0],
                right: xs.at(-1),
                top: ys[0],
                bottom: ys.at(-1),
            },
        ];
    });
}

/*
 * Puts the text into the cells. The rest stays in its order, and a table
 * stands where its first text was.
 */
export function sortOut(items, grids) {
    const parts = [];
    const used = new Set();
    const isInside = (item, box) => {
        const x = item.x + Math.min(item.width, 6) / 2;
        const y = item.y + item.size * 0.3;

        return (
            x >= box.left && x <= box.right && y <= box.top && y >= box.bottom
        );
    };

    items.forEach((item) => {
        const grid = grids.find((one) => isInside(item, one));
        const cell = grid?.rows
            .flatMap(({ cells }) => cells)
            .find((one) => isInside(item, one));

        if (cell) {
            cell.items.push(item);

            if (!used.has(grid) && item.text.trim() !== '') {
                used.add(grid);
                parts.push({ grid });
            }
        } else if (parts.at(-1)?.items) {
            parts.at(-1).items.push(item);
        } else {
            parts.push({ items: [item] });
        }
    });

    return parts;
}
