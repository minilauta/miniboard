const env = process.env.NODE_ENV
const fs = require('fs');
const path = require('path');
const copy = require("copy-webpack-plugin");
const terser = require('terser-webpack-plugin');

// plugins: public/plugins/<name>/index.js is built to public/dist/plugins/<name>/index.js
// NOTE: dependOn leaves out the modules that are already in the main bundle (e.g. the polyfills), so bundle.js has to be
//       loaded before them, see src/common/templates/scripts.phtml
const plugins_dir = path.resolve(__dirname, 'public', 'plugins');
const plugin_entries = Object.fromEntries(
  fs.readdirSync(plugins_dir)
    .filter((name) => fs.existsSync(path.join(plugins_dir, name, 'index.js')))
    .map((name) => [`plugins/${name}/index`, { import: `./public/plugins/${name}/index.js`, dependOn: 'bundle' }])
);

module.exports = {
  mode: env || 'development',
  entry: {
    // NOTE: polyfill_data_view.js has to be loaded before the polyfills that babel adds to index.js
    'bundle': ['./public/js/polyfill_data_view.js', './public/js/index.js'],
    'polyfill_ie8': './public/js/polyfill_ie8.js',
    'tegaki/tegaki': { import: './public/vendor/tegaki/tegaki.js', dependOn: 'bundle' },
    ...plugin_entries
  },
  output: {
    filename: '[name].js',
    path: path.resolve(__dirname, 'public', 'dist'),
    publicPath: '/dist/'
  },
  module: {
    rules: [
      {
        // NOTE: a classic script, it would replace the exports of its module (module.exports = UZIP)
        test: /tegaki\.js$/,
        parser: { commonjs: false }
      },
      {
        test: /\.m?js$/,
        exclude: /node_modules/,
        use: {
          loader: 'babel-loader',
          options: {
            presets: [
              ['@babel/preset-env', {
                targets: [
                  'ie >= 6',
                  'firefox >= 12'
                ],
                debug: ['development', 'none'].includes(env) ? true : false,
                useBuiltIns: 'usage',
                corejs: '3.26'
              }]
            ]
          }
        }
      }
    ]
  },
  optimization: {
    // NOTE: ie8 quotes the reserved words that are used as property names, e.g. promise['catch'],
    //       Tegaki finds its tools and events by the names of their classes
    minimizer: [new terser({ terserOptions: { ie8: true, keep_fnames: /^Tegaki/ } })]
  },
  target: ['development', 'none'].includes(env) ? ['web'] : ['web', 'es5'],
  devServer: {
    proxy: [
      {
        context: ['/'],
        target: 'http://127.0.0.1:80',
      },
    ],
    watchFiles: [
      'public/**/*.php',
      'public/**/*.phtml',
      'public/**/*.js',
      'public/**/*.css',
      'src/**/*.php',
      'src/**/*.phtml',
    ],
    client: {
      overlay: false,
    },
    hot: false,
    open: true,
    compress: true,
    port: 9000
  },
  plugins: [
    new copy({
      patterns: [
        {
          from: path.resolve(__dirname, 'node_modules', '@ruffle-rs', 'ruffle'),
          to: path.resolve(__dirname, 'public', 'dist', 'ruffle')
        },
        {
          from: path.resolve(__dirname, 'public', 'vendor', 'tegaki', '*.css'),
          to: path.resolve(__dirname, 'public', 'dist', 'tegaki', '[name][ext]')
        },
        {
          from: path.resolve(__dirname, 'public', 'vendor', 'chiptune2js'),
          to: path.resolve(__dirname, 'public', 'dist', 'chiptune2js')
        }
      ]
    })
  ]
}
