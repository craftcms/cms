/*jshint esversion: 6 */
/* globals module, require, __dirname */
const {getConfig} = require('@craftcms/webpack');
const path = require('path');
const CopyWebpackPlugin = require('copy-webpack-plugin');
const {packageDirectorySync} = require('package-directory');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path: __dirname + '/../../../cms-assets/resources/legacy/d3/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            context: packageDirectorySync({cwd: require.resolve('d3-format')}),
            from: 'locale/*.json',
            to: 'd3-format/',
          },
          {
            context: packageDirectorySync({
              cwd: require.resolve('d3-time-format'),
            }),
            from: 'locale/*.json',
            to: 'd3-time-format/',
          },
        ],
      }),
    ],
  },
});
