/**
 * The wp-scripts defaults with three changes: entries live in assets/src, the
 * bundles land in assets/dist, and PDF.js is copied there as it is.
 */
const fs = require('fs');
const path = require('path');
const CopyPlugin = require('copy-webpack-plugin');
const defaultConfig = require('@wordpress/scripts/config/webpack.config');

/*
 * The endings change from .mjs to .js: many servers send .mjs with a type
 * browsers refuse to run.
 */
const library = path.dirname(require.resolve('pdfjs-dist/package.json'));
const { version } = JSON.parse(
    fs.readFileSync(path.join(library, 'package.json'), 'utf8')
);
const pdfjs = [
    { from: `${library}/legacy/build/pdf.min.mjs`, to: 'pdfjs/pdf.min.js' },
    {
        from: `${library}/legacy/build/pdf.worker.min.mjs`,
        to: 'pdfjs/pdf.worker.min.js',
    },
    { from: `${library}/cmaps/*.bcmap`, to: 'pdfjs/cmaps/[name][ext]' },
    { from: `${library}/LICENSE`, to: 'pdfjs/LICENSE.txt', toType: 'file' },
    {
        from: `${library}/package.json`,
        to: 'pdfjs/version.txt',
        toType: 'file',
        transform: () =>
            `PDF.js ${version}, not changed. Source: https://github.com/mozilla/pdf.js/tree/v${version}\n`,
    },
];

module.exports = {
    ...defaultConfig,
    entry: {
        'fluko-admin-ui': './assets/src/fluko-admin-ui.js',
        admin: './assets/src/admin.js',
    },
    output: {
        ...defaultConfig.output,
        path: path.resolve(__dirname, 'assets/dist'),
    },
    // PDF.js is loaded only for a PDF.
    performance: { hints: false },
    plugins: [
        ...defaultConfig.plugins,
        new CopyPlugin({
            // Minified already.
            patterns: pdfjs.map((file) => ({
                ...file,
                info: { minimized: true },
            })),
        }),
    ],
};
