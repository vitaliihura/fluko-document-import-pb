/** Writes an archive without compression: pictures are compressed already. */
const TABLE = Uint32Array.from({ length: 256 }, (_, number) => {
    let value = number;

    for (let bit = 0; bit < 8; bit++) {
        // eslint-disable-next-line no-bitwise -- the definition of CRC-32.
        value = value & 1 ? 0xedb88320 ^ (value >>> 1) : value >>> 1;
    }

    return value;
});

export function crc32(bytes) {
    let value = 0xffffffff;

    for (const byte of bytes) {
        // eslint-disable-next-line no-bitwise -- the definition of CRC-32.
        value = TABLE[(value ^ byte) & 0xff] ^ (value >>> 8);
    }

    // eslint-disable-next-line no-bitwise -- the definition of CRC-32.
    return (value ^ 0xffffffff) >>> 0;
}

function record(signature, fields) {
    const size = fields.reduce((sum, [bytes]) => sum + bytes, 4);
    const view = new DataView(new ArrayBuffer(size));
    let offset = 4;

    view.setUint32(0, signature, true);
    fields.forEach(([bytes, value]) => {
        view[bytes === 2 ? 'setUint16' : 'setUint32'](offset, value, true);
        offset += bytes;
    });

    return new Uint8Array(view.buffer);
}

/*
 * Takes a list of { name, bytes }, returns parts for a Blob. The date is
 * always the same, so the same content gives the same archive.
 */
export function zip(files) {
    const encoder = new TextEncoder();
    const parts = [];
    const directory = [];
    let offset = 0;

    files.forEach(({ name, bytes }) => {
        const title = encoder.encode(name);
        const common = [
            [2, 20],
            // Names are in UTF-8.
            [2, 0x0800],
            [2, 0],
            [2, 0],
            [2, 0x21],
            [4, crc32(bytes)],
            [4, bytes.length],
            [4, bytes.length],
            [2, title.length],
            [2, 0],
        ];
        const header = record(0x04034b50, common);

        parts.push(header, title, bytes);
        directory.push(
            record(0x02014b50, [
                [2, 20],
                ...common,
                [2, 0],
                [2, 0],
                [2, 0],
                [4, 0],
                [4, offset],
            ]),
            title
        );
        offset += header.length + title.length + bytes.length;
    });

    const size = directory.reduce((sum, part) => sum + part.length, 0);

    return [
        ...parts,
        ...directory,
        record(0x06054b50, [
            [2, 0],
            [2, 0],
            [2, files.length],
            [2, files.length],
            [4, size],
            [4, offset],
            [2, 0],
        ]),
    ];
}
