/**
 * Plugin page behaviour. Every part looks for its own data attribute and
 * does nothing when it is absent.
 */
import './admin.scss';
import { request, serverStopped, wait } from './js/api';
import { readPdf } from './js/pdf';
import { run } from './js/run.mjs';
import { upload } from './js/upload.mjs';

const settingsUrl = () => {
    const url = new URL(window.location.href);

    url.search = '?page=' + url.searchParams.get('page');

    return url;
};

function showError(place, message) {
    const box = place.querySelector('[data-docimport-error]');

    if (box) {
        box.querySelector('p').textContent = message;
        box.hidden = message === '';
    }
}

function showSuccess(place, message) {
    const box = place.querySelector('[data-docimport-success]');

    box.querySelector('p').textContent = message;
    box.hidden = message === '';
}

// Downloads a file on the server. Leaves for the preview when there is one.
async function followLink(place, body) {
    const answer = await request('POST', '/links', body);

    if (answer.url) {
        window.location.assign(answer.url);
    } else {
        showSuccess(place, answer.message);
    }

    return !answer.url;
}

// Keeps a button off while its request runs, with the text from data-busy.
async function busy(button, work) {
    const text = button.textContent;

    button.disabled = true;
    button.textContent = button.dataset.busy || text;

    try {
        await work();
    } catch (error) {
        button.disabled = false;
        button.textContent = text;

        throw error;
    }
}

/*
 * The page comes with the submit button off: before the script is ready the
 * browser would send the form itself and leave for another screen.
 */
function ready(form) {
    form.querySelector('[type="submit"]').disabled = false;
}

function uploadForm(form) {
    const place = form.parentElement;
    const button = form.querySelector('[type="submit"]');

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        showError(place, '');
        showSuccess(place, '');

        const chosen = form.elements.namedItem('file').files[0];
        const url = form.elements.namedItem('link').value.trim();
        const text = button.textContent;

        if (!chosen && !url) {
            showError(place, form.dataset.empty);
            return;
        }

        busy(button, async () => {
            if (!chosen) {
                const isStaying = await followLink(place, {
                    url,
                    document: Number(form.dataset.document),
                });

                if (isStaying) {
                    button.disabled = false;
                    button.textContent = text;
                }

                return;
            }

            const showShare = (label) => (share) => {
                button.textContent = `${label} ${Math.floor(share * 100)}%`;
            };
            const pdf = JSON.parse(form.dataset.pdf);
            const file = /\.pdf$/i.test(chosen.name)
                ? await readPdf(chosen, {
                      ...pdf,
                      onProgress: showShare(pdf.reading),
                  })
                : chosen;
            const key = await upload({
                file,
                chunk: Number(form.dataset.chunk),
                send: (name, offset, piece) => {
                    const body = new window.FormData();
                    body.append('piece', piece, 'piece');
                    body.append('key', name);
                    body.append('offset', offset);

                    return request('POST', '/files', body);
                },
                onProgress: showShare(form.dataset.uploading),
                wait,
            });

            button.textContent = button.dataset.busy;
            window.location.assign(
                (
                    await request('POST', '/imports', {
                        key,
                        name: chosen.name,
                        document: Number(form.dataset.document),
                    })
                ).url
            );
        }).catch((error) => showError(place, error.message));
    });
    ready(form);
}

// Shows both versions of a page and takes the answer.
async function compare(button, heading, { path, query, choose }) {
    const dialog = document.getElementById(button.dataset.docimportCompare);
    const table = dialog.querySelector('table');
    const text = button.textContent;
    let rows = '';

    await busy(button, async () => {
        rows = (await request('GET', path, undefined, query)).rows;
    });
    button.disabled = false;
    button.textContent = text;
    dialog.querySelector('h2').textContent = heading;
    // Built and escaped by WordPress on the server.
    table.tBodies[0].innerHTML = rows;
    table.hidden = rows === '';
    dialog.querySelector('[data-docimport-same]').hidden = rows !== '';
    dialog.querySelectorAll('[data-docimport-take]').forEach((take) => {
        take.onclick = () => {
            choose(take.dataset.docimportTake);
            dialog.close();
        };
    });
    dialog.onclose = () => button.focus();
    dialog.showModal();
}

function preview(form) {
    const rows = Array.from(form.querySelectorAll('[data-docimport-page]'));
    const byPosition = new Map(
        rows.map((row) => [row.dataset.docimportPage, row])
    );
    const keep = (row) => row.querySelector('[data-docimport-keep]');
    const title = (row) => row.querySelector('[data-docimport-title]');
    const conflicts = Array.from(
        form.querySelectorAll('[data-docimport-conflict]')
    );
    const choice = (line, side) => line.querySelector(`[value="${side}"]`);
    let isLeaving = false;

    const isEdited = () =>
        conflicts.some((line) => choice(line, 'file').checked) ||
        rows.some(
            (row) =>
                (keep(row) && keep(row).checked !== keep(row).defaultChecked) ||
                title(row).value !== title(row).defaultValue
        );

    const update = () => {
        let count = 0;
        const changes = {};

        // Parents come first, so their state is known already.
        rows.forEach((row) => {
            const parent = byPosition.get(row.dataset.parent);
            const isUnder = parent?.classList.contains('is-off') ?? false;
            const isOff = isUnder || keep(row)?.checked === false;

            row.classList.toggle('is-off', isOff);
            title(row).disabled = isOff;

            if (keep(row)) {
                keep(row).disabled = isUnder;
            }

            if (!isOff) {
                count++;
                changes[row.dataset.change] =
                    (changes[row.dataset.change] || 0) + 1;
            }
        });

        const number = new Intl.NumberFormat(document.documentElement.lang);

        form.querySelectorAll('[data-docimport-changes]').forEach((line) => {
            const pages = changes[line.dataset.docimportChanges] || 0;

            line.hidden = pages === 0;
            line.querySelector('b').textContent = number.format(pages);
        });

        form.querySelector('[data-docimport-count]').textContent =
            number.format(count);
    };

    const reload = (changed) => {
        const url = new URL(window.location.href);

        ['level', 'type', 'bold', 'status', 'builder'].forEach((name) => {
            const field = form.elements.namedItem(name);

            url.searchParams.delete(name);

            if (field) {
                url.searchParams.set(
                    name,
                    field.type === 'checkbox'
                        ? Number(field.checked)
                        : field.value
                );
            }
        });

        // New headings need a new choice of the level.
        if (changed === 'bold') {
            url.searchParams.delete('level');
        }

        isLeaving = true;
        window.location.assign(url);
    };

    form.querySelectorAll('[data-docimport-reload]').forEach((field) => {
        const isCheckbox = field.type === 'checkbox';
        const initial = isCheckbox ? field.checked : field.value;

        field.addEventListener('change', () => {
            // eslint-disable-next-line no-alert -- a plain question before work is lost.
            if (!isEdited() || window.confirm(form.dataset.leave)) {
                reload(field.name);
            } else if (isCheckbox) {
                field.checked = initial;
            } else {
                field.value = initial;
            }
        });
    });

    window.addEventListener('beforeunload', (event) => {
        if (!isLeaving && isEdited()) {
            event.preventDefault();
        }
    });

    conflicts.forEach((line) => {
        const button = line.querySelector('[data-docimport-compare]');

        button.addEventListener('click', () =>
            compare(button, line.querySelector('strong').textContent, {
                path: `/imports/${form.dataset.docimportPreview}/compare`,
                query: {
                    position: line.dataset.docimportConflict,
                    level: form.elements.namedItem('level').value,
                    numbers: Number(
                        form.elements.namedItem('numbers')?.checked ?? true
                    ),
                    bold: Number(
                        form.elements.namedItem('bold')?.checked ?? false
                    ),
                },
                choose: (side) => {
                    choice(line, side).checked = true;
                },
            }).catch((error) => showError(form, error.message))
        );
    });

    const status = form.elements.namedItem('status');
    const showStatus = () => {
        const chosen = status.selectedOptions[0];
        const menu = form.querySelector('[data-docimport-menu]');

        document.getElementById(
            status.getAttribute('aria-describedby')
        ).textContent = chosen.dataset.hint;

        if (menu) {
            menu.hidden =
                chosen.value !== 'publish' || form.dataset.type !== 'page';
        }
    };

    form.addEventListener('change', update);
    status.addEventListener('change', showStatus);
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        showError(form, '');

        const value = (name) => form.elements.namedItem(name);
        const titles = {};

        rows.forEach((row) => {
            const text = title(row).value.trim();

            if (text !== '' && text !== title(row).defaultValue) {
                titles[row.dataset.docimportPage] = text;
            }
        });

        busy(form.querySelector('[type="submit"]'), async () => {
            const answer = await request(
                'POST',
                `/imports/${form.dataset.docimportPreview}/start`,
                {
                    level: Number(value('level').value),
                    numbers: value('numbers')?.checked ?? false,
                    bold: value('bold')?.checked ?? false,
                    type: value('type')?.value ?? 'page',
                    parent: Number(value('parent')?.value ?? 0),
                    status: value('status').value,
                    builder: value('builder')?.value ?? '',
                    skipped: rows
                        .filter((row) => keep(row)?.checked === false)
                        .map((row) => Number(row.dataset.docimportPage)),
                    from_file: conflicts
                        .filter((line) => choice(line, 'file').checked)
                        .map((line) => Number(line.dataset.docimportConflict)),
                    titles,
                }
            );
            isLeaving = true;
            window.location.assign(answer.url);
        }).catch((error) =>
            showError(form, error.isOffline ? serverStopped() : error.message)
        );
    });
    // The browser may restore fields after going back.
    update();
    showStatus();
    ready(form);
}

function discard(button) {
    button.addEventListener('click', () =>
        busy(button, async () => {
            const answer = await request(
                'DELETE',
                `/imports/${button.dataset.docimportDiscard}`
            );
            window.location.assign(answer.url);
        }).catch((error) =>
            showError(button.closest('.fluko-admin'), error.message)
        )
    );
}

/** The import on this page, shared by the progress bar and the undo dialog. */
const current = { isStopped: false, resume: null, finished: null };

function showProgress(card, progress) {
    const percent = progress.total
        ? Math.floor((100 * progress.done) / progress.total)
        : 0;

    card.querySelector('[data-docimport-percent]').textContent = percent + '%';
    card.querySelector('.fluko-meter__track').setAttribute(
        'aria-valuenow',
        percent
    );
    card.querySelector('.fluko-meter__bar').style.setProperty(
        '--fluko-meter-value',
        percent + '%'
    );
}

function progressCard(card) {
    const id = card.dataset.docimportRun;
    const status = card.querySelector('[data-docimport-status]');
    const again = card.querySelector('[data-docimport-continue]');
    // The same choice about changed pages as when the undo began.
    const withEdited =
        window.sessionStorage.getItem('fluko-docimport-undo-' + id) === '1';

    const start = async () => {
        current.isStopped = false;
        again.hidden = true;
        showError(card, '');
        status.textContent = status.dataset.running;

        try {
            const state = await run({
                step: () =>
                    request(
                        'POST',
                        `/imports/${id}/${card.dataset.action}`,
                        card.dataset.action === 'undo'
                            ? { with_edited: withEdited }
                            : undefined
                    ),
                onProgress: (progress) => {
                    status.textContent = status.dataset.running;
                    showProgress(card, progress);
                },
                onWait: () => {
                    status.textContent = status.dataset.waiting;
                },
                isStopped: () => current.isStopped,
                wait,
            });

            if (state === 'undone') {
                leaveUndone();
            } else if (current.isStopped) {
                // Even a finished import waits here for the answer about undo.
                status.textContent = status.dataset.paused;
            } else {
                window.location.reload();
            }
        } catch (error) {
            status.textContent = status.dataset.paused;
            showError(card, error.message);
            again.hidden = false;
        }
    };

    current.resume = () => {
        current.finished = start();
    };
    again.addEventListener('click', current.resume);

    if (card.dataset.auto === '1') {
        current.resume();
    }
}

function leaveUndone() {
    const url = settingsUrl();
    url.searchParams.set('undone', '1');
    window.location.assign(url);
}

function showSummary(dialog, summary) {
    const counts = {
        trash: summary.isForever ? 0 : summary.toTrash,
        forever: summary.isForever ? summary.toTrash : 0,
        restore: summary.toRestore,
        published: summary.published,
        children: summary.withChildren.length,
        edited: summary.edited.length,
    };

    Object.entries(counts).forEach(([name, count]) => {
        const row = dialog.querySelector(`[data-count="${name}"]`);

        row.hidden = count === 0;
        row.querySelector('b').textContent = count;
    });
    dialog.querySelector('[data-docimport-edited]').hidden =
        counts.edited === 0;
}

function undo(button) {
    const dialog = document.getElementById(button.dataset.docimportUndo);
    const path = `/imports/${dialog.dataset.import}/undo`;
    const confirm = dialog.querySelector('[data-docimport-undo-confirm]');
    let isConfirmed = false;

    button.addEventListener('click', async () => {
        button.disabled = true;
        // The step that runs now ends first, then nothing changes the numbers.
        current.isStopped = true;

        try {
            await current.finished;
            showSummary(dialog, await request('GET', path));
            showError(dialog, '');
            dialog.showModal();
        } catch (error) {
            showError(button.closest('section'), error.message);
        }

        button.disabled = false;
    });

    dialog.addEventListener('close', () => {
        if (!isConfirmed) {
            current.resume?.();
        }

        button.focus();
    });

    confirm.addEventListener('click', () =>
        busy(confirm, async () => {
            isConfirmed = true;

            const withEdited = dialog.querySelector(
                '[data-docimport-edited] input'
            ).checked;

            window.sessionStorage.setItem(
                'fluko-docimport-undo-' + dialog.dataset.import,
                withEdited ? '1' : '0'
            );
            await run({
                step: () => request('POST', path, { with_edited: withEdited }),
                onProgress: () => {},
                onWait: () => {},
                isStopped: () => false,
                wait,
            });
            leaveUndone();
        }).catch((error) => {
            isConfirmed = false;
            showError(dialog, error.message);
        })
    );
}

function watch(form) {
    const submit = form.querySelector('[type="submit"]');
    const check = form.querySelector('[data-docimport-check]');
    const id = Number(form.dataset.docimportWatch);
    const act = async (button, work) => {
        const text = button.textContent;

        showError(form, '');
        showSuccess(form, '');

        try {
            await busy(button, work);
            button.disabled = false;
            button.textContent = text;
        } catch (error) {
            showError(form, error.message);
        }
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        act(submit, async () => {
            const answer = await request('POST', `/documents/${id}/link`, {
                period: form.elements.namedItem('period').value,
                mode: form.elements.namedItem('mode').value,
            });
            showSuccess(form, answer.message);
        });
    });
    check.addEventListener('click', () =>
        act(check, () => followLink(form, { document: id }))
    );
    ready(form);
}

function publish(button) {
    const card = button.closest('section');
    const total = Number(button.dataset.total);

    button.addEventListener('click', () => {
        // eslint-disable-next-line no-alert -- publishing is seen by visitors at once.
        if (!window.confirm(button.dataset.confirm)) {
            return;
        }

        showError(card, '');
        busy(button, async () => {
            let after = -1;

            while (after !== null) {
                const answer = await request(
                    'POST',
                    `/documents/${button.dataset.docimportPublish}/publish`,
                    { after }
                );
                after = answer.after;
                button.textContent = `${button.dataset.busy} ${total - answer.left} / ${total}`;
            }

            window.location.reload();
        }).catch((error) => showError(card, error.message));
    });
}

const parts = {
    '[data-docimport-upload]': uploadForm,
    '[data-docimport-preview]': preview,
    '[data-docimport-discard]': discard,
    '[data-docimport-run]': progressCard,
    '[data-docimport-undo]': undo,
    '[data-docimport-publish]': publish,
    '[data-docimport-watch]': watch,
};

Object.entries(parts).forEach(([selector, start]) =>
    document.querySelectorAll(selector).forEach(start)
);

// These come switched off as well: a click made too early would do nothing.
['discard', 'undo', 'publish', 'compare', 'check'].forEach((name) =>
    document
        .querySelectorAll(`button[data-docimport-${name}]`)
        .forEach((button) => {
            button.disabled = false;
        })
);
