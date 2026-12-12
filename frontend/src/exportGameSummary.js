const typeNames = { foul: 'Фол', goal: 'Гол', var: 'VAR', save: 'Сейв' }
const goalNames = { near: 'Ближние', far: 'Дальние' }
const width = 1200, padding = 48, lineHeight = 32
const font = 'Inter, "Segoe UI", Arial, sans-serif'
const colors = { background: '#0d1914', panel: '#17271f', alternate: '#14231b', header: '#20382a', border: '#2b4034', text: '#e8f3ed', muted: '#a7b9af', accent: '#a6e8b9' }

function wrapText(context, value, maxWidth) {
  const lines = []
  let line = ''
  for (const paragraph of String(value).split('\n')) {
    for (const word of paragraph.split(/\s+/)) {
      const candidate = line ? `${line} ${word}` : word
      if (context.measureText(candidate).width <= maxWidth) { line = candidate; continue }
      if (line) { lines.push(line); line = '' }
      for (const char of word) {
        if (line && context.measureText(line + char).width > maxWidth) { lines.push(line); line = '' }
        line += char
      }
    }
    lines.push(line); line = ''
  }
  return lines
}

export async function downloadGameSummary(report) {
  await document.fonts.ready
  const canvas = document.createElement('canvas')
  const context = canvas.getContext('2d')
  if (!context) throw new Error('Браузер не поддерживает создание изображения.')
  const commands = []
  let y = padding
  function text(value, size = 26, color = colors.text, weight = 'normal', spaceAfter = 18) {
    context.font = `${weight} ${size}px ${font}`
    const lines = wrapText(context, value, width - padding * 2)
    const top = y, step = Math.ceil(size * 1.35)
    commands.push(() => {
      context.font = `${weight} ${size}px ${font}`; context.fillStyle = color
      lines.forEach((line, i) => context.fillText(line, padding, top + i * step))
    })
    y += lines.length * step + spaceAfter
  }
  function table(headers, rows, columns) {
    const tableTop = y
    let tableHeight
    commands.push(() => {
      context.save(); context.beginPath()
      context.roundRect(padding, tableTop, width - padding * 2, tableHeight, 16)
      context.clip()
    })
    for (const [index, values] of [headers, ...rows].entries()) {
      const isHeader = index === 0
      context.font = `${isHeader ? 'bold' : 'normal'} 25px ${font}`
      const cells = values.map((value, i) => wrapText(context, value, columns[i] - 24))
      const height = Math.max(...cells.map(lines => lines.length)) * lineHeight + 24
      const top = y
      commands.push(() => {
        context.fillStyle = isHeader ? colors.header : index % 2 ? colors.panel : colors.alternate
        context.fillRect(padding, top, width - padding * 2, height)
        context.font = `${isHeader ? 'bold' : 'normal'} 25px ${font}`
        let x = padding
        cells.forEach((lines, col) => {
          const points = headers[col] === 'О'
          context.fillStyle = points ? colors.accent : isHeader ? colors.muted : colors.text
          context.font = `${isHeader || points ? 'bold' : 'normal'} 25px ${font}`
          lines.forEach((line, row) => context.fillText(line, x + 12, top + 12 + row * lineHeight))
          x += columns[col]
        })
        context.strokeStyle = colors.border; context.lineWidth = 1
        context.beginPath(); context.moveTo(padding, top + height); context.lineTo(width - padding, top + height); context.stroke()
      })
      y += height
    }
    tableHeight = y - tableTop
    commands.push(() => {
      context.restore(); context.strokeStyle = colors.border; context.lineWidth = 1
      context.beginPath(); context.roundRect(padding, tableTop, width - padding * 2, tableHeight, 16); context.stroke()
    })
    y += 32
  }

  text('ИТОГИ ИГРЫ', 24, colors.accent, 'bold', 12)
  text(report.name, 42, colors.text, 'bold')
  const date = new Date(report.starts_at).toLocaleDateString('ru-RU', { timeZone: 'UTC' })
  text(date, 25, colors.muted, 'normal', 30)
  text('Итоговая таблица', 30, colors.text, 'bold')
  const standings = [...report.standings].sort((a, b) => b.points - a.points || a.position - b.position)
  table(['№', 'Команда', 'И', 'В', 'Н', 'П', 'О'], standings.map((row, i) => [i + 1, row.name, row.played, row.wins, row.draws, row.losses, row.points]), [64, 570, 94, 94, 94, 94, 94])
  text('И — игры · В — победы · Н — ничьи · П — поражения · О — очки', 22, colors.muted)
  text('В результатах учтены только полностью завершённые круги.', 22, colors.muted, 'normal', 32)
  if (report.notes.length) {
    text('Все пометки', 30, colors.text, 'bold')
    table(['Время', 'Тип', 'Ворота'], report.notes.map(note => [
      note.occurred_time, typeNames[note.type] || note.type, goalNames[note.goal_side] || 'Не указаны',
    ]), [300, 360, 444])
  }

  const height = y + padding
  // Keep the entire report within common mobile canvas size and memory limits.
  const scale = Math.min(1, Math.sqrt(14000000 / (width * height)), 16000 / height)
  canvas.width = Math.ceil(width * scale); canvas.height = Math.ceil(height * scale)
  context.scale(scale, scale)
  context.fillStyle = colors.background; context.fillRect(0, 0, width, height)
  context.textBaseline = 'top'
  commands.forEach(draw => draw())
  const blob = await new Promise((resolve, reject) => canvas.toBlob(value => value ? resolve(value) : reject(new Error('Не удалось создать PNG. Попробуйте другой браузер.')), 'image/png'))
  const url = URL.createObjectURL(blob)
  try {
    const link = document.createElement('a')
    link.href = url; link.download = `football-${report.id}-${report.starts_at.slice(0, 10)}.png`
    document.body.append(link); link.click(); link.remove()
  } finally { setTimeout(() => URL.revokeObjectURL(url), 30000) }
}
