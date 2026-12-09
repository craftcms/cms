/* jshint esversion: 6 */
/* globals module, require, __dirname */
const {getConfig} = require('@craftcms/webpack');
const path = require('path');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const {packageDirectorySync} = require('package-directory');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path: __dirname + '/../../../cms-assets/resources/legacy/codemirror/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            from: path.join(
              packageDirectorySync({cwd: require.resolve('codemirror')}),
              'lib/codemirror.js'
            ),
          },
          {
            from: path.join(
              packageDirectorySync({cwd: require.resolve('codemirror')}),
              'mode/javascript/javascript.js'
            ),
          },
          {
            from: path.join(
              packageDirectorySync({cwd: require.resolve('codemirror')}),
              'lib/codemirror.css'
            ),
          },
        ],
      }),
    ],
  },
});
