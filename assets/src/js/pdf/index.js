/**
 * Reads a PDF in the browser and gives an archive to upload instead of it.
 * PDF.js is large, so it is loaded only when a PDF is chosen.
 */
import { convert } from './convert.mjs';
import { zip } from './zip.mjs';

/** The site makes smaller copies of larger pictures anyway. */
const LARGEST = 2560;
/** Photos of this size and more are saved as JPEG. */
const HEAVY = 200 * 1024;

const toBlob = (canvas, type, quality) =>
    new Promise((resolve) => canvas.toBlob(resolve, type, quality));

/* Colours of a picture as a canvas wants them. */
function pixels({ width, height, data }) {
    const image = new window.ImageData(width, height);
    const channels = data.length / (width * height);

    if (channels >= 3) {
        for (let from = 0, to = 0; to < image.data.length; to += 4) {
            image.data[to] = data[from];
            image.data[to + 1] = data[from + 1];
            image.data[to + 2] = data[from + 2];
            image.data[to + 3] = channels === 4 ? data[from + 3] : 255;
            from += channels;
        }

        return image;
    }

    // One bit is one dot, every row begins with a new byte.
    const row = Math.ceil(width / 8);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const byte = data[y * row + Math.floor(x / 8)];
            const isLight = Math.floor(byte / 2 ** (7 - (x % 8))) % 2 === 1;

            image.data.set(
                isLight ? [255, 255, 255, 255] : [0, 0, 0, 255],
                (y * width + x) * 4
            );
        }
    }

    return image;
}

async function encode(picture) {
    const { width, height } = picture;
    const share = Math.min(1, LARGEST / Math.max(width, height));
    const source =
        picture.bitmap ?? (await window.createImageBitmap(pixels(picture)));
    const canvas = document.createElement('canvas');

    canvas.width = Math.max(1, Math.round(width * share));
    canvas.height = Math.max(1, Math.round(height * share));

    const context = canvas.getContext('2d');

    context.drawImage(source, 0, 0, canvas.width, canvas.height);

    let type = 'png';
    let blob = await toBlob(canvas, 'image/png');

    if (blob?.size > HEAVY) {
        const { data } = context.getImageData(
            0,
            0,
            canvas.width,
            canvas.height
        );
        const isOpaque = data.every(
            (value, index) => index % 4 !== 3 || value === 255
        );
        const photo = isOpaque ? await toBlob(canvas, 'image/jpeg', 0.9) : null;

        if (photo && photo.size < blob.size / 2) {
            type = 'jpg';
            blob = photo;
        }
    }

    return blob
        ? { type, bytes: new Uint8Array(await blob.arrayBuffer()) }
        : null;
}

const CODES = {
    PasswordException: 'password',
    InvalidPDFException: 'broken',
};

/*
 * base is the address of the folder with PDF.js, messages has a text for every
 * code of an error. Resolves to a file for the usual upload.
 */
export async function readPdf(file, { base, messages, onProgress }) {
    let library;

    try {
        library = await import(/* webpackIgnore: true */ `${base}pdf.min.js`);
    } catch {
        throw new Error(messages.old);
    }

    library.GlobalWorkerOptions.workerSrc = `${base}pdf.worker.min.js`;

    const task = library.getDocument({
        data: new Uint8Array(await file.arrayBuffer()),
        cMapUrl: `${base}cmaps/`,
        fontExtraProperties: true,
        useSystemFonts: false,
        disableFontFace: true,
        verbosity: 0,
    });

    try {
        const files = await convert(await task.promise, {
            OPS: library.OPS,
            encode,
            onProgress,
        });

        return new window.File(zip(files), `${file.name}.zip`, {
            type: 'application/zip',
        });
    } catch (error) {
        const code = CODES[error.name] ?? error.code ?? 'failed';

        throw new Error(messages[code] ?? messages.failed, { cause: error });
    } finally {
        task.destroy();
    }
}
