import tailwind from 'bun-plugin-tailwind'

await Bun.build({
  entrypoints: ['./assets/app.tsx'],
  outdir: './public/build',
  naming: { entry: '[name].[ext]', asset: '[name].[ext]' },
  publicPath: '/build/',
  target: 'browser',
  plugins: [tailwind],
  minify: true,
  define: { 'process.env.NODE_ENV': '"production"' },
})
