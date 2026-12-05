import { createRequire } from 'node:module'
import { join } from 'node:path'
import { text } from 'node:stream/consumers'
import { pathToFileURL } from 'node:url'

const site = createRequire(join(process.argv[2], 'site/package.json'))
const { createMarkdownProcessor } = await import(pathToFileURL(site.resolve('@astrojs/markdown-remark')).href)
const markdown = await createMarkdownProcessor({ syntaxHighlight: false, smartypants: false })
const pages = JSON.parse(await text(process.stdin))
for (const [name, source] of Object.entries(pages)) {
  pages[name] = (await markdown.render(source)).code
}
process.stdout.write(JSON.stringify(pages))
