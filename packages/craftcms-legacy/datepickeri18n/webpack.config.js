/* jshint esversion: 6 */
/* globals module, require, __dirname */
const {getConfig} = require('@craftcms/webpack');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const path = require('path');
const {packageDirectorySync} = require('package-directory');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path:
        __dirname + '/../../../cms-assets/resources/legacy/datepickeri18n/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            context: path.join(
              packageDirectorySync({cwd: require.resolve('jquery-ui')}),
              'ui',
              'i18n'
            ),
            from: '*',
            to: '.',
          },
        ],
      }),
    ],
  },
});
