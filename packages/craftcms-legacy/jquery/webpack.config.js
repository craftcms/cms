/* jshint esversion: 6 */
/* globals module, require, __dirname */
const {getConfig} = require('@craftcms/webpack');
const CopyWebpackPlugin = require('copy-webpack-plugin');

module.exports = getConfig({
  context: __dirname,
  config: {
    output: {
      path: __dirname + '/../../../cms-assets/resources/legacy/jquery/dist',
    },
    plugins: [
      new CopyWebpackPlugin({
        patterns: [
          {
            from: require.resolve('jquery'),
          },
          // Restores the APIs jQuery 4 removed, which bundled plugins such as
          // blueimp File Upload and jquery.payment, and third-party plugins, still call.
          {
            from: require.resolve('jquery-migrate'),
          },
        ],
      }),
    ],
  },
});
