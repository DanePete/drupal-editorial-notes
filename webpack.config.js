/**
 * @file
 * Builds the CKEditor 5 plugin against Drupal core's CKEditor 5 DLL.
 *
 * This follows core's own modules/ckeditor5/webpack.config.js: every plugin
 * in js/ckeditor5_plugins is built to js/build/<plugin>.js as a UMD library
 * named CKEditor5.<plugin>, and imports from "ckeditor5/src/*" resolve to the
 * DLL core already loads, so nothing of CKEditor itself is bundled.
 *
 * The DLL manifest is found through Node's module resolution: from this
 * module's own node_modules after "npm install", or from core's when
 * NODE_PATH points at core/node_modules.
 */

/* eslint-disable import/no-unresolved */
// webpack and its plugins are build-time devDependencies (see package.json).

const path = require('node:path');
const fs = require('node:fs');
const webpack = require('webpack');
const TerserPlugin = require('terser-webpack-plugin');

const manifest = require.resolve(
  'ckeditor5/build/ckeditor5-dll.manifest.json',
  {
    paths: [
      __dirname,
      ...(process.env.NODE_PATH || '').split(path.delimiter).filter(Boolean),
    ],
  },
);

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
    plugins: [
      new webpack.BannerPlugin('cspell:disable'),
      new webpack.DllReferencePlugin({
        // eslint-disable-next-line global-require, import/no-dynamic-require
        manifest: require(manifest),
        scope: 'ckeditor5/src',
        name: 'CKEditor5.dll',
      }),
    ],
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
