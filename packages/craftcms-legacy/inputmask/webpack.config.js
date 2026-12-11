/* jshint esversion: 6 */
/* globals module, require */
const {getConfig} = require('@craftcms/webpack');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const {packageDirectorySync} = require('package-directory');
const path = require('path');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path: __dirname + '/../../../cms-assets/resources/legacy/inputmask/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            context: path.join(
              packageDirectorySync({cwd: require.resolve('inputmask')}),
              'dist'
            ),
            from: './jquery.inputmask.js',
            to: './jquery.inputmask.bundle.js',
          },
        ],
      }),
    ],
  },
});
