/**
 * @file
 * Builds the CKEditor 5 plugin against the CKEditor 5 that core loads.
 *
 * This follows core's own modules/ckeditor5/webpack.config.js: every plugin
 * in js/ckeditor5_plugins is built to js/build/<plugin>.js as a UMD library
 * named CKEditor5.<plugin>, and nothing of CKEditor itself is bundled.
 *
 * Imports from "ckeditor5/src/*" are webpack externals, resolved when the
 * plugin loads. Drupal 12 loads CKEditor 5's UMD build, the CKEDITOR global,
 * and deprecates the DLL (CKEditor5.dll()) that Drupal 11 loads instead; the
 * same file uses whichever core provides, testing for CKEDITOR as core's own
 * DLL shim does. CKEditor 4 also used that global name, so the test asks for
 * one of CKEditor 5's classes.
 */

/* eslint-disable import/no-unresolved */
// webpack and its plugins are build-time devDependencies (see package.json).

const path = require('node:path');
const fs = require('node:fs');
const webpack = require('webpack');
const TerserPlugin = require('terser-webpack-plugin');

/**
 * Maps "ckeditor5/src/<package>" to CKEDITOR, or to the DLL's module.
 */
function ckeditorExternal({ request }, callback) {
  const match = /^ckeditor5\/src\/([\w-]+)$/.exec(request || '');
  if (!match) {
    callback();
    return;
  }
  callback(
    null,
    `var (typeof CKEDITOR !== 'undefined' && CKEDITOR.Plugin ? CKEDITOR : CKEditor5.dll('./src/${match[1]}.js'))`,
  );
}

const pluginsDir = path.resolve(__dirname, 'js/ckeditor5_plugins');

const builds = fs
  .readdirSync(pluginsDir)
  .filter((item) => fs.statSync(path.join(pluginsDir, item)).isDirectory())
  .map((dir) => ({
    mode: 'production',
    optimization: {
      minimize: true,
      minimizer: [
        new TerserPlugin({
          terserOptions: { format: { comments: false } },
          test: /\.js(\?.*)?$/i,
          extractComments: false,
        }),
      ],
      moduleIds: 'named',
    },
    entry: {
      path: path.resolve(pluginsDir, dir, 'src/index.js'),
    },
    output: {
      path: path.resolve(__dirname, 'js/build'),
      filename: `${dir}.js`,
      library: ['CKEditor5', dir],
      libraryTarget: 'umd',
      libraryExport: 'default',
    },
    plugins: [new webpack.BannerPlugin('cspell:disable')],
    externals: [ckeditorExternal],
    module: {
      rules: [{ test: /\.svg$/, type: 'asset/source' }],
    },
  }));

module.exports = (env, argv) =>
  argv.mode === 'development'
    ? builds.map((build) => ({
        ...build,
        mode: 'development',
        optimization: { ...build.optimization, minimize: false },
        devtool: false,
      }))
    : builds;
