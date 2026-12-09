/* jshint esversion: 6 */
/* globals module, require, __dirname */
const {getConfig} = require('@craftcms/webpack');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const {packageDirectorySync} = require('package-directory');
const path = require('path');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path: __dirname + '/../../../cms-assets/resources/legacy/axios/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            from: path.join(
              packageDirectorySync({cwd: require.resolve('axios')}),
              'dist/axios.js'
            ),
          },
        ],
      }),
    ],
  },
});
