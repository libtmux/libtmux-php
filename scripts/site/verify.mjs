import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { execFileSync, spawnSync } from 'node:child_process'
import { copyFileSync, linkSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, unlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { pathToFileURL } from 'node:url'

const [docs, output, publisherSha, sourceSha] = process.argv.slice(2)
const read = (path) => JSON.parse(readFileSync(path, 'utf8'))
const load = (path) => import(pathToFileURL(join(docs, path)).href)
const git = (root, ...args) => execFileSync('git', ['-C', root, ...args])
const native = read(join(output, 'native-api.json'))
const model = read(join(output, 'php-model.json'))
const paths = read(join(output, 'php-paths.json'))
const php = process.env.LIBTMUX_DOCS_CHECKOUT_PHP
const { verifyBuild } = await load('scripts/publication-provenance.mjs')
const { extractPhp } = await load('packages/api-model/src/languages/php.ts')
const { PORT_BY_SLUG, productAvailable } = await load('site/src/lib/ports.ts')
const { INVENTORY } = await load('site/src/lib/port-inventory.ts')
const { collectDestinations, inventoryCoverage } = await load('scripts/lib/destination-verification.mjs')
const identity = { port: 'php', version: 'latest', locale: 'en', prefix: 'en/php/latest',
  repository: 'libtmux/libtmux-php', publisherRepository: 'libtmux/docs', publisherSha, sourceSha }
const prefix = join(output, 'assembled', identity.prefix)
const scratch = mkdtempSync(join(tmpdir(), 'php-docs-verifier-'))
try {
  const record = verifyBuild(prefix, identity)
  assert.equal(record.docs.sha, publisherSha)
  assert.deepEqual(record.sources.map(({ product, sha }) => ({ product, sha })), [{ product: 'core', sha: sourceSha }])
  assert.equal(native.revision, sourceSha)
  assert.equal(model.revision, sourceSha)
  assert.equal(paths.revision, sourceSha)
  execFileSync('php', [native.exporter.path, '--native'], { cwd: php })
  assert.deepEqual(native, read(join(php, 'build/site/api.json')), 'native documentation differs from the selected commit')
  const declarations = new Map(model.symbols.map((entry) => [entry.id, entry]))
  for (const symbol of native.symbols) {
    const rendered = declarations.get(symbol.id)
    assert.deepEqual(rendered?.doc, symbol.doc, symbol.id + ' PHPDoc')
    assert.deepEqual(rendered?.nativeDocumentation, symbol.nativeDocumentation, symbol.id + ' source comment')
    assert.deepEqual(rendered?.signatures[0].raises, symbol.signatures[0].raises, symbol.id + ' throws')
    for (const example of symbol.doc?.examples ?? []) {
      const path = example.sourceUrl.split('/reference/sources/')[1]?.replace(/\/$/, '')
      assert(path?.startsWith('examples/'), symbol.id + ' example path')
      assert.equal(example.code, native.sources[path], symbol.id + ' example bytes')
    }
  }
  const guides = read(join(output, 'guide-sources.json'))
  assert.deepEqual(guides.source, { repository: identity.repository, revision: sourceSha })
  for (const { path, content } of guides.guides) assert.equal(content, git(php, 'show', sourceSha + ':' + path).toString(), path)
  const home = read(join(output, 'home-example.json'))
  assert.equal(home.sourceRevision, sourceSha)
  assert.equal(home.sourceTree, git(php, 'rev-parse', sourceSha + '^{tree}').toString().trim())
  for (const file of home.files) assert.equal(file.code, git(php, 'show', sourceSha + ':' + file.name).toString(), file.name)
  assert.equal(model.sources.length, 1)
  assert.equal(model.sources[0].package, identity.repository)
  assert.deepEqual(model.nativeProvenance.exporter, native.exporter)
  const digest = (bytes) => createHash('sha256').update(bytes).digest('hex')
  assert.equal(digest(git(php, 'show', sourceSha + ':' + native.exporter.path)), native.exporter.sha256)
  assert.equal(git(php, 'log', '-1', '--format=%H', sourceSha, '--', native.exporter.path).toString().trim(), native.exporter.revision)
  for (const { path, sha256 } of native.inputs) {
    assert.equal(digest(git(php, 'show', sourceSha + ':' + path)), sha256, path)
  }
  const registered = PORT_BY_SLUG.php
  assert(registered.privateSource && registered.versionedDocs && registered.renderer === 'astro')
  assert.equal(registered.packages.length, 1)
  for (const product of ['workspace', 'mcp']) assert.equal(productAvailable(registered, product), false)
  assert.deepEqual(INVENTORY.php.map(({ label, status }) => ({ label, status })), [{ label: identity.repository, status: 'configured-unpublished' }])
  assert.equal(collectDestinations({ php: INVENTORY.php }, {}).size, 0)
  assert.match(inventoryCoverage({ php: INVENTORY.php }, ['php']).join('\n'), /no available library source or publication/)
  const edits = [
    [(a) => { a.repository = 'libtmux/docs' }, /repository/],
    [(a) => { a.revision = 'a'.repeat(40) }, /revision/],
    [(a) => { a.symbols.push(a.symbols[0]) }, /duplicate/],
    [(a) => { a.symbols[0].parent = 'missing' }, /parent/],
    [(a) => { a.symbols[0].source.file = '../private.php' }, /source path/],
    [(a) => { a.symbols[0].source.line = 100000 }, /source line/],
    [(a) => { a.symbols[0].source.line = 1 }, /declaration line/],
    [(a) => { a.fields.pop() }, /catalogue coverage/],
    [(a) => { a.sources['src/Server.php'] += '\\n' }, /input contents/],
  ]
  for (const [edit, why] of edits) {
    const modified = structuredClone(native)
    edit(modified)
    assert.throws(() => extractPhp(modified, sourceSha), why)
  }
  const nativePath = join(php, 'build/site/api.json')
  const original = readFileSync(nativePath)
  const sourceEdits = [
    [(a) => { a.exporter.sha256 = '0'.repeat(64) }, /exporter differs/],
    [(a) => { a.sources['src/Absent.php'] = 'absent'; a.inputs.push({ path: 'src/Absent.php', sha256: digest('absent') }) }, /absent from the selected corpus/],
    [(a) => { a.sources['examples/bootstrap.php'] += '\n'; a.inputs.find((f) => f.path === 'examples/bootstrap.php').sha256 = digest(a.sources['examples/bootstrap.php']) }, /differs from its selected Git revision/],
  ]
  try {
    for (const [edit, reason] of sourceEdits) {
      const changed = structuredClone(native)
      edit(changed)
      writeFileSync(nativePath, JSON.stringify(changed))
      const result = spawnSync(process.execPath, ['scripts/gen-api-model.mjs', '--port', 'php'], { cwd: docs, encoding: 'utf8' })
      assert.notEqual(result.status, 0)
      assert.match(result.stderr, reason)
    }
  } finally { writeFileSync(nativePath, original) }

  const cloneTree = (src, dst) => {
    mkdirSync(dst, { recursive: true })
    for (const entry of readdirSync(src, { withFileTypes: true })) {
      const from = join(src, entry.name)
      const to = join(dst, entry.name)
      if (entry.isDirectory()) {
        cloneTree(from, to)
      } else {
        try {
          linkSync(from, to)
        } catch {
          copyFileSync(from, to)
        }
      }
    }
  }
  const corrupt = join(scratch, 'modified-artifact')
  cloneTree(prefix, corrupt)
  unlinkSync(join(corrupt, 'index.html'))
  writeFileSync(join(corrupt, 'index.html'), 'modified output')
  assert.throws(() => verifyBuild(corrupt, identity), /content inventory differs/)
  rmSync(corrupt, { recursive: true })
  const wrongPublisher = join(scratch, 'wrong-publisher')
  cloneTree(prefix, wrongPublisher)
  assert.throws(() => verifyBuild(wrongPublisher, { ...identity, publisherSha: 'f'.repeat(40) }), /publisher|workflow|docs SHA/i)
  const workflow = git(docs, 'show', publisherSha + ':.github/workflows/reusable-deploy.yml').toString()
  const step = /- name: Validate path-prefix[\s\S]*?        run: \|\n((?: {10}[^\n]*\n|\n)*)/.exec(workflow)[1].replace(/^ {10}/gm, '')
  const routes = [
    ['php/latest', 'php', 'latest', true],
    ['php', 'php', 'latest', false],
    ['php/latest', 'raku', 'latest', false],
    ['php/..', 'php', '..', false],
    ['php/invalid/version', 'php', 'invalid/version', false],
    ['manifest', '', 'latest', false],
  ]
  for (const [path, port, version, valid] of routes) {
    const envFile = join(scratch, 'path.env')
    writeFileSync(envFile, '')
    const result = spawnSync('bash', ['-c', step], { encoding: 'utf8', env: {
      PATH: process.env.PATH, GITHUB_REPOSITORY: identity.repository, GITHUB_ENV: envFile,
      PREFIX_IN: path, PORT_IN: port, VERSION_IN: version, KIND_IN: 'trunk', DEFAULT_IN: 'true', LIBTMUX_DOCS_LOCALE: 'en',
    } })
    assert.equal(result.status === 0, valid, path + ': ' + result.stderr)
    if (valid) assert.equal(readFileSync(envFile, 'utf8').trim(), 'PREFIX=en/php/latest')
  }
  const proof = { sourceSha, publisherSha, exporter: native.exporter, files: record.files.length, nativeInputs: native.inputs.length,
    declarations: native.symbols.length, fields: native.fields.length, adapterNegatives: edits.length + sourceEdits.length,
    publisherNegatives: 2, publisherPrefixCases: routes.length, outboundPackageDestinations: 0 }
  writeFileSync(join(output, 'verification.json'), JSON.stringify(proof, null, 2) + '\n')
  console.log(JSON.stringify(proof))
} finally { rmSync(scratch, { recursive: true, force: true }) }
