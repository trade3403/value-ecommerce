const SRC = /^\/api\/app\/v1\/products\/[1-9][0-9]{0,19}\/media\/[1-9][0-9]{0,19}$/
const TAGS = new Set(['p', 'br', 'h2', 'h3', 'strong', 'em', 'u', 'span', 'ul', 'ol', 'li', 'img'])

function decode(value) {
  return String(value)
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&')
}

function styleOf(raw) {
  const style = {}
  for (const part of String(raw || '').split(';')) {
    const [name, value] = part.split(':').map((item) => (item || '').trim().toLowerCase())
    if (name === 'text-align' && ['left', 'center', 'right'].includes(value)) style.textAlign = value
    if (name === 'color' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/.test(value)) style.color = value
  }
  return style
}

export function parseDetailHtml(html) {
  if (typeof html !== 'string' || !html) return []
  const root = { children: [] }
  const stack = [root]
  const token = /<!--[\s\S]*?-->|<\/?([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>|([^<]+)/g
  let match
  while ((match = token.exec(html))) {
    if (match[0].startsWith('<!--')) continue
    if (match[3] != null) {
      stack[stack.length - 1].children.push({ type: 'text', text: decode(match[3]) })
      continue
    }
    const tag = match[1].toLowerCase()
    const closing = match[0][1] === '/'
    if (closing) {
      for (let i = stack.length - 1; i > 0; i--) {
        if (stack[i].tag === tag) {
          stack.length = i
          break
        }
      }
      continue
    }
    if (!TAGS.has(tag)) continue
    if (tag === 'br') {
      stack[stack.length - 1].children.push({ type: 'element', tag: 'br', children: [] })
      continue
    }
    if (tag === 'img') {
      const src = (match[2].match(/\bsrc="([^"]+)"/) || [])[1] || ''
      const alt = decode((match[2].match(/\balt="([^"]*)"/) || [])[1] || '')
      if (SRC.test(src)) stack[stack.length - 1].children.push({ type: 'element', tag: 'img', src, alt, children: [] })
      continue
    }
    const styleAttr = (match[2].match(/\bstyle="([^"]*)"/) || [])[1] || ''
    const node = { type: 'element', tag, style: styleOf(styleAttr), children: [] }
    stack[stack.length - 1].children.push(node)
    if (!/\/>$/.test(match[0])) stack.push(node)
  }
  return root.children
}
