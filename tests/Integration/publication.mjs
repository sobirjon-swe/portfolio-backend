import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { once } from 'node:events'
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:net'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

assert.equal(process.argv.length, 4, 'Usage: node tests/Integration/publication.mjs <dist> <seed>')
const dist = resolve(process.argv[2])
const seed = resolve(process.argv[3])
const source = fileURLToPath(new URL('../../portfolio/', import.meta.url))
const workspace = mkdtempSync(join(tmpdir(), 'portfolio-publication-'))
const api = join(workspace, 'api')
const cms = join(workspace, 'state')
const contentFile = join(cms, 'admin', 'content.json')
const slug = 'docco-crm'
const title = 'Publication fixture <&>'
const summary = 'Private until published'
const customSlug = 'published-fixture'
let child

try {
  cpSync(source, join(api, 'portfolio'), { recursive: true })
  cpSync(seed, join(workspace, 'portfolio-frontend', 'v9', 'seed'), { recursive: true })
  mkdirSync(join(cms, 'admin'), { recursive: true })
  const state = JSON.parse(readFileSync(join(seed, 'defaults.json'), 'utf8'))
  const project = state.collections.projects.find(row => row.id === slug)
  assert(project)
  for (const lang of ['uz', 'en', 'ru']) {
    project[lang].title = title
    project[lang].summary = summary
  }
  const custom = structuredClone(project)
  custom.id = customSlug
  custom.en.title = 'A newly published case'
  state.collections.projects.push(custom)
  const article = {id: 'post-fixture', kind: 'blog', published: true, date: '2026-12-14', url: '',
    legacyPath: '/blog/Existing_Story'}
  const announcement = {id: 'news-fixture', kind: 'news', published: true, date: '2026-12-13', url: ''}
  for (const lang of ['uz', 'en', 'ru']) {
    article[lang] = {title: lang + ' editorial fixture <&>', summary: lang + ' summary', body: lang + ' first line\nsecond line\n\nNew paragraph <strong>'}
    announcement[lang] = {title: lang + ' news fixture', summary: '', body: lang + ' news body'}
  }
  state.collections.posts.push(article, announcement)
  const save = () => {
    writeFileSync(contentFile + '.new', JSON.stringify(state))
    renameSync(contentFile + '.new', contentFile)
  }
  save()

  const listener = createServer()
  listener.listen(0, '127.0.0.1')
  await once(listener, 'listening')
  const port = listener.address().port
  await new Promise(resolveClose => listener.close(resolveClose))
  const router = join(api, 'router.php')
  writeFileSync(router, `<?php
if (str_starts_with($_SERVER['REQUEST_URI'], '/_portfolio')) {
    http_response_code(404);
    return;
}
require __DIR__ . '/portfolio/bridge.php';
`)
  child = spawn(process.env.PORTFOLIO_TEST_PHP || 'php', ['-S', '127.0.0.1:' + port, router], {
    cwd: api,
    env: { ...process.env, PORTFOLIO_FRONTEND_ROOT: dist, PORTFOLIO_DATA: cms },
    stdio: ['ignore', 'ignore', 'pipe'],
  })
  await Promise.race([
    once(child.stderr, 'data'),
    once(child, 'exit').then(([code]) => { throw Error('PHP server exited: ' + code) }),
  ])
  child.stderr.resume()
  const request = async (path, status, method = 'GET') => {
    const response = await fetch('http://127.0.0.1:' + port + path, {
      method, redirect: 'error', signal: AbortSignal.timeout(5000),
    })
    const raw = await response.text()
    assert.equal(response.status, status, path + ' ' + raw.slice(0, 100))
    assert.match(response.headers.get('cache-control') || '', /\bno-store\b/, path)
    return raw
  }
  const prefixes = ['', '/en', '/ru']
  const projectImages = {
    'docco-crm': 'docco-crm.webp',
    trackora: 'trackora.webp',
    portfolio: 'portfolio.webp',
  }
  for (const prefix of prefixes) {
    const lang = prefix.slice(1) || 'uz'
    const raw = await request(prefix + '/projects/' + slug, 200)
    assert(raw.includes('<h1>Publication fixture &lt;&amp;&gt;</h1>'), prefix)
    assert(raw.includes('<meta name="description" content="' + summary + '">'), prefix)
    assert((await request(prefix + '/work', 200)).includes('/projects/' + slug), prefix)
    for (const [projectId, image] of Object.entries(projectImages)) {
      const page = await request(prefix + '/projects/' + projectId, 200)
      assert.match(page, /<meta property="og:title" content="[^"]+ · Sobirjon Qurbonov">/)
      assert(page.includes('https://sobirjonswe.com/projects/' + projectId + '/share.webp'), page.slice(0, 1200))
      assert(existsSync(join(dist, '_portfolio', 'share', image)))
    }
    const description = html => html.match(/<meta name="description" content="([^"]+)"/)[1]
    assert.notEqual(description(await request(prefix + '/for-hr', 200)), description(await request(prefix + '/resume', 200)))
    const list = await request(prefix + '/blog', 200)
    const news = await request(prefix + '/news', 200)
    assert.match(list, /<h1>[^<]+<\/h1>/)
    assert(list.includes(prefix + article.legacyPath))
    assert(!list.includes('first line') && !list.includes('noindex'))
    assert(news.includes(prefix + '/news/' + announcement.id))
    const detail = await request(prefix + article.legacyPath, 200)
    assert(detail.includes('<h1>' + lang + ' editorial fixture &lt;&amp;&gt;</h1>'))
    assert(detail.includes('first line<br>\nsecond line') && detail.includes('New paragraph &lt;strong&gt;'))
    assert(detail.includes('<link rel="canonical" href="https://sobirjonswe.com' + prefix + article.legacyPath + '">'))
    for (const other of prefixes) {
      assert(detail.includes('hreflang="' + (other.slice(1) || 'uz') + '" href="https://sobirjonswe.com' + other + article.legacyPath))
    }
    const alias = await fetch('http://127.0.0.1:' + port + prefix + article.legacyPath + '/index.html', {redirect: 'manual'})
    assert.equal(alias.status, 301)
    assert.equal(alias.headers.get('location'), prefix + article.legacyPath)
    assert((await request(prefix + '/news/' + announcement.id, 200)).includes(lang + ' news body'))
    assert((await request(prefix + '/work', 200)).includes(prefix + article.legacyPath))
    await request(prefix + '/blog/not-published', 404)
  }
  for (const projectId of Object.keys(projectImages)) {
    const image = await fetch('http://127.0.0.1:' + port + '/projects/' + projectId + '/share.webp')
    assert.equal(image.headers.get('content-type'), 'image/webp')
    assert.equal(Buffer.from(await image.arrayBuffer()).toString('ascii', 8, 12), 'WEBP')
  }
  assert((await request('/sitemap.xml', 200)).includes('/ru' + article.legacyPath))
  assert((await request('/en/projects/' + customSlug, 200)).includes('<h1>A newly published case</h1>'))

  project.published = false
  custom.published = false
  article.published = false
  announcement.published = false
  save()
  await request('/projects/' + slug + '/share.webp', 404)
  for (const prefix of prefixes) {
    const list = await request(prefix + '/blog', 200)
    assert(list.includes('noindex') && !list.includes('editorial fixture'))
    const work = await request(prefix + '/work', 200)
    assert(!work.includes('editorial fixture'))
    for (const path of [article.legacyPath, article.legacyPath + '/index.html', '/news/' + announcement.id]) {
      assert(!(await request(prefix + path, 404)).includes('fixture'))
    }
    const casePath = prefix + '/projects/' + slug
    for (const alias of [casePath, casePath + '/', casePath + '/index.html?lang=uz']) {
      const missing = await request(alias, 404)
      assert(!missing.includes(summary) && !missing.includes(title), alias)
    }
    assert.equal(await request(casePath, 404, 'HEAD'), '')
    await request(prefix + '/projects/' + customSlug, 404)
    for (const page of ['/', '/work', '/for-hr', '/for-clients', '/resume']) {
      const url = prefix + page
      const raw = await request(url, 200)
      for (const hidden of [slug, customSlug, title, summary, 'DOCCO CRM']) {
        assert(!raw.includes(hidden), url + ' leaks ' + hidden)
      }
      const staticFile = join(dist, url, 'index.html')
      assert(!readFileSync(staticFile, 'utf8').includes(slug), staticFile)
    }
    assert(!existsSync(join(dist, prefix, 'projects')), prefix + ' has public static project shells')
  }
  const filtered = await request('/api/v1/portfolio/content/en', 200)
  assert(!filtered.includes(slug) && !filtered.includes(customSlug))
  const sitemap = await request('/sitemap.xml', 200)
  assert(!sitemap.includes(slug) && !sitemap.includes(customSlug))
  assert(sitemap.includes('/projects/trackora') && sitemap.includes('/en/work'))
  assert(!readFileSync(join(dist, 'sitemap.xml'), 'utf8').includes('/projects/'))
  assert(!sitemap.includes('/blog') && !sitemap.includes('/news'))

  writeFileSync(contentFile, '{')
  await request('/projects/' + slug, 503)
  await request('/work', 503)
  await request('/blog', 503)
  await request('/en' + article.legacyPath, 503)
  await request('/sitemap.xml', 503)
  await request('/api/v1/portfolio/content/en', 503)
  project.published = true
  article.published = true
  save()
  assert((await request('/projects/' + slug, 200)).includes(summary))
  assert((await request('/sitemap.xml', 200)).includes('/ru/projects/' + slug))
  assert((await request('/sitemap.xml', 200)).includes('/ru' + article.legacyPath))
  console.log('Project and editorial publication pass for raw HTML, three languages, sitemap, failure and republishing')
} finally {
  if (child && child.exitCode === null && child.signalCode === null) {
    const closed = once(child, 'close')
    child.kill()
    await closed
  }
  rmSync(workspace, { recursive: true, force: true })
}
