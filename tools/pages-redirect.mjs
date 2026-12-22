#!/usr/bin/env node
// Build docs.nene-php.com as redirect pages to the documentation on ayane.co.jp.
// One page per Markdown file, so no site generator is needed: every old URL sends the reader
// (and search engines, via canonical + immediate refresh) to the same page under ayane.co.jp.
//
//   node tools/pages-redirect.mjs <outDir>
//
// The old site was MkDocs with directory URLs: docs/development/foo.md was served at /development/foo/.
// ayane.co.jp publishes the pages listed in docs/.pages (home, overview, tutorials, how-to guides)
// at /en/docs/nene/<path>.html. Every other page (ADRs, journal, field trials, ...) was built but
// unlisted; those old URLs now open the Markdown file on GitHub instead.
// Heading anchors are the same on both sites, so the #fragment is carried over.
import fs from 'node:fs'
import path from 'node:path'

const out = process.argv[2]
if (!out) {
  console.error('usage: pages-redirect.mjs <outDir>')
  process.exit(2)
}
const SRC = 'docs'
const NEW = 'https://ayane.co.jp/en/docs/nene/'
const GITHUB = 'https://github.com/hideyukiMORI/NeNe/blob/main/docs/'

// Pages listed in docs/.pages: single files ("- Home: index.md") and whole folders ("- tutorials").
const listed = new Set()
for (const m of fs.readFileSync(path.join(SRC, '.pages'), 'utf8').matchAll(/^\s*-\s*(?:[^:\n]+:\s*)?(\S+)\s*$/gm)) {
  const target = m[1]
  if (target.endsWith('.md')) listed.add(target)
  else for (const f of fs.readdirSync(path.join(SRC, target))) if (f.endsWith('.md')) listed.add(`${target}/${f}`)
}

function walk(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
    const p = path.join(dir, e.name)
    return e.isDirectory() ? walk(p) : [path.relative(SRC, p).split(path.sep).join('/')]
  })
}

const esc = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')
function page(to) {
  const u = esc(to)
  return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Moved to ayane.co.jp</title>
<link rel="canonical" href="${u}">
<meta http-equiv="refresh" content="0; url=${u}">
<script>location.replace(${JSON.stringify(to)} + location.hash)</script>
</head>
<body>
<p>This documentation has moved to <a href="${u}">${u}</a>.</p>
</body>
</html>
`
}

fs.rmSync(out, { recursive: true, force: true })
let toAyane = 0
let toGithub = 0
for (const id of walk(SRC)) {
  // README.md was excluded from the MkDocs site (exclude_docs), so it had no URL.
  if (!id.endsWith('.md') || id === 'README.md') continue
  // MkDocs serves a folder's index.md, or else its README.md, at the folder URL (/adr/).
  const base = path.posix.basename(id)
  const isIndex = base === 'index.md' || base === 'README.md'
  const oldDir = isIndex ? id.slice(0, -base.length) : id.slice(0, -3) + '/'
  let to
  if (listed.has(id)) {
    to = NEW + (base === 'index.md' ? oldDir : id.slice(0, -3) + '.html')
    toAyane++
  } else {
    to = GITHUB + id
    toGithub++
  }
  const file = path.join(out, oldDir, 'index.html')
  fs.mkdirSync(path.dirname(file), { recursive: true })
  fs.writeFileSync(file, page(to))
}
fs.writeFileSync(path.join(out, '404.html'), page(NEW))
// Keep the custom domain.
fs.copyFileSync(path.join(SRC, 'CNAME'), path.join(out, 'CNAME'))
console.log(`redirect pages: ${toAyane} to ayane.co.jp, ${toGithub} to GitHub`)
