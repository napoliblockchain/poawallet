/**
 * Attestato PDF di una certificazione confermata (SIP-047 passo W4), costruito nel browser.
 * Stesso documento dell'attestato di BlockCert (blockcert-worker, public/js/attestation.js, SIP-013):
 * dati e testi tradotti arrivano da BlockCert attraverso il server del wallet, che li confronta con la
 * certificazione salvata. Librerie (pdf-lib, uqr) e logo dal bundle, passati dal chiamante.
 * Non è un certificato notarile: la prova è la registrazione sulla blockchain, raggiungibile dal QR.
 */

const A4 = [595.28, 841.89]
const MARGIN = 50
const GREEN = [0x2d / 255, 0xbf / 255, 0x6b / 255]
const DARK = [0.1, 0.12, 0.11]
const GREY = [0.38, 0.4, 0.39]

function formatUtc(seconds) {
  return `${new Date(seconds * 1000).toISOString().slice(0, 19).replace('T', ' ')} UTC`
}

/** Standard PDF fonts only cover WinAnsi: replace anything else (emoji, CJK...) with '?'. */
function safeText(font, text) {
  let out = ''
  for (const ch of String(text)) {
    try {
      font.encodeText(ch)
      out += ch
    } catch {
      out += '?'
    }
  }
  return out
}

/** Word wrap; words longer than the line (hashes, addresses) are split by characters. */
function wrap(font, size, text, maxWidth) {
  const lines = []
  let line = ''
  const push = (word) => {
    const candidate = line ? `${line} ${word}` : word
    if (font.widthOfTextAtSize(candidate, size) <= maxWidth) {
      line = candidate
      return
    }
    if (line) lines.push(line)
    line = ''
    if (font.widthOfTextAtSize(word, size) <= maxWidth) {
      line = word
      return
    }
    let chunk = ''
    for (const ch of word) {
      if (font.widthOfTextAtSize(chunk + ch, size) > maxWidth) {
        lines.push(chunk)
        chunk = ch
      } else {
        chunk += ch
      }
    }
    line = chunk
  }
  for (const word of String(text).split(/\s+/).filter(Boolean)) push(word)
  if (line) lines.push(line)
  return lines
}

/**
 * Builds the attestation PDF. Pure: libraries and logo are passed in, so it also runs in Node tests.
 * @param {{ data: Record<string, any>, labels: Record<string, string>, locale: string }} payload
 * @param {{ pdfLib: any, encode: (text: string, options?: any) => { size: number, data: boolean[][] }, logoPng?: ArrayBuffer | Uint8Array | null, now?: Date }} options
 * @returns {Promise<{ bytes: Uint8Array, fileName: string }>}
 */
export async function buildAttestationPdf({ data, labels, locale }, { pdfLib, encode, logoPng = null, now = new Date() }) {
  const { PDFDocument, StandardFonts, rgb } = pdfLib

  const doc = await PDFDocument.create()
  doc.setTitle(`${labels.title} #${data.certificationId}`)
  doc.setSubject(labels.subtitle)
  doc.setAuthor('BlockCert')
  doc.setCreator('BlockCert')
  doc.setProducer('BlockCert')
  doc.setLanguage(locale === 'it' ? 'it-IT' : 'en')
  doc.setCreationDate(now)
  doc.setModificationDate(now)

  const page = doc.addPage(A4)
  const regular = await doc.embedFont(StandardFonts.Helvetica)
  const bold = await doc.embedFont(StandardFonts.HelveticaBold)
  const mono = await doc.embedFont(StandardFonts.Courier)
  const [width, height] = A4
  const contentWidth = width - MARGIN * 2
  const color = (c) => rgb(c[0], c[1], c[2])
  let y = height

  const text = (value, { font = regular, size = 10, x = MARGIN, maxWidth = contentWidth, tint = DARK, lineGap = 3 } = {}) => {
    for (const line of wrap(font, size, safeText(font, value), maxWidth)) {
      y -= size + lineGap
      page.drawText(line, { x, y, size, font, color: color(tint) })
    }
  }

  // Header band
  page.drawRectangle({ x: 0, y: height - 92, width, height: 92, color: color(DARK) })
  page.drawRectangle({ x: 0, y: height - 96, width, height: 4, color: color(GREEN) })
  if (logoPng) {
    try {
      const logo = await doc.embedPng(logoPng)
      page.drawImage(logo, { x: MARGIN, y: height - 74, width: 48, height: 48 })
    } catch {
      // logo is decorative
    }
  }
  page.drawText('BLOCKCERT', { x: MARGIN + 60, y: height - 44, size: 18, font: bold, color: color(GREEN) })
  page.drawText(safeText(regular, labels.subtitle), { x: MARGIN + 60, y: height - 64, size: 10, font: regular, color: rgb(0.85, 0.88, 0.86) })
  y = height - 96 - 24

  text(labels.title, { font: bold, size: 18 })
  y -= 10

  const section = (title) => {
    y -= 14
    text(title.toUpperCase(), { font: bold, size: 9, tint: GREEN })
    page.drawLine({ start: { x: MARGIN, y: y - 4 }, end: { x: width - MARGIN, y: y - 4 }, thickness: 0.5, color: color(GREEN) })
    y -= 8
  }
  const field = (label, value, { monospace = false } = {}) => {
    const top = y
    text(label, { size: 8, tint: GREY })
    y = top
    // 8.5 pt Courier keeps a 32-byte hex value (66 chars) on one line
    text(value, { font: monospace ? mono : regular, size: monospace ? 8.5 : 10, x: MARGIN + 150, maxWidth: contentWidth - 150 })
    y -= 6
  }

  section(labels.sectionDocument)
  field(labels.documentTitle, data.title)
  field(labels.documentType, data.documentType)
  field(labels.fingerprint, data.documentHash, { monospace: true })

  section(labels.sectionCertification)
  field(labels.certifiedAt, formatUtc(data.certifiedAt))
  field(labels.certificationId, data.certificationId)
  field(labels.certifier, data.walletAddress, { monospace: true })

  section(labels.sectionBlockchain)
  field(labels.network, `${data.chainName} (chainId ${data.numericChainId})`)
  field(labels.contract, data.contractAddress, { monospace: true })
  field(labels.transaction, data.txHash, { monospace: true })
  if (data.blockNumber !== null) field(labels.block, String(data.blockNumber))

  // How to verify + QR code
  section(labels.verifyTitle)
  const qrSize = 110
  const qrTop = y - 4
  const qr = encode(data.verifyUrl, { ecc: 'M', border: 0 })
  const cell = qrSize / qr.size
  for (let row = 0; row < qr.size; row++) {
    for (let col = 0; col < qr.size; col++) {
      if (qr.data[row][col]) {
        page.drawRectangle({ x: width - MARGIN - qrSize + col * cell, y: qrTop - (row + 1) * cell, width: cell, height: cell, color: rgb(0, 0, 0) })
      }
    }
  }
  const textWidth = contentWidth - qrSize - 20
  text(labels.verifySteps, { maxWidth: textWidth })
  y -= 6
  text(data.verifyUrl, { font: mono, size: 8, maxWidth: textWidth, tint: GREY })
  y = Math.min(y, qrTop - qrSize) - 6

  section(labels.noteTitle)
  text(labels.noteText, { size: 9, tint: GREY, lineGap: 4 })

  // Footer
  const footer = safeText(regular, labels.generatedOn.replace('{date}', formatUtc(Math.floor(now.getTime() / 1000))))
  page.drawLine({ start: { x: MARGIN, y: 52 }, end: { x: width - MARGIN, y: 52 }, thickness: 0.5, color: color(GREY) })
  page.drawText(footer, { x: MARGIN, y: 38, size: 8, font: regular, color: color(GREY) })

  return { bytes: await doc.save(), fileName: `${labels.fileName}-${data.certificationId}.pdf` }
}
