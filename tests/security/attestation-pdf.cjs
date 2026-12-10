// Attestato PDF nel browser (SIP-047 passo W4, web/bundles/certify/attestation-pdf.js): stesso modulo e stesse
// librerie del bundle (pdf-lib, uqr), dati e testi nel formato che il server del wallet passa al browser.
'use strict';
const { readFileSync } = require('node:fs');
const { pathToFileURL } = require('node:url');

const root = process.env.NAPAY_TEST_APP_ROOT || require('node:path').resolve(__dirname, '../..');
let checks = 0;
function check(condition, label) {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
}
const bundle = (file) => pathToFileURL(`${root}/web/bundles/certify/${file}`).href;

(async () => {
    const [{ buildAttestationPdf }, pdfLib, { encode }] = await Promise.all([
        import(bundle('attestation-pdf.js')), import(bundle('vendor/pdf-lib.esm.min.js')), import(bundle('vendor/uqr.js')),
    ]);
    const logoPng = readFileSync(`${root}/web/bundles/certify/blockcert-icon-96.png`);
    const labels = Object.fromEntries(['title', 'subtitle', 'sectionDocument', 'documentTitle', 'documentType', 'fingerprint',
        'sectionCertification', 'certifiedAt', 'certificationId', 'certifier', 'sectionBlockchain', 'network', 'contract',
        'transaction', 'block', 'verifyTitle', 'verifySteps', 'noteTitle', 'noteText', 'generatedOn', 'fileName']
        .map((key) => [key, key === 'generatedOn' ? 'Generato il {date} da BlockCert.' : key === 'fileName' ? 'attestato-blockcert' : 'Testo ' + key]));
    labels.title = 'Attestato di certificazione su blockchain';
    const data = {
        requestId: 41, title: 'Verbale assemblea 2026 – così 🙂', documentType: 'Generico', documentHash: 'ab'.repeat(32),
        walletAddress: '0x' + 'cd'.repeat(20), chainId: 'eip155:2118', chainName: 'Napoli Blockchain', numericChainId: 2118,
        contractAddress: '0x' + 'ef'.repeat(20), txHash: '0x' + '12'.repeat(32), blockNumber: 123456, certifiedAt: 1765360000,
        certificationId: '7', verifyUrl: 'https://blockcert.example/verify?chain=eip155%3A2118&tx=0x' + '12'.repeat(32), explorerUrl: null,
    };
    const now = new Date('2026-12-10T10:00:00Z');
    const pdf = await buildAttestationPdf({ data, labels, locale: 'it' }, { pdfLib, encode, logoPng, now });
    check(pdf.fileName === 'attestato-blockcert-7.pdf', 'File name from the translated label and the certification id');
    check(Buffer.from(pdf.bytes.slice(0, 5)).toString() === '%PDF-', 'A PDF document is built');
    const doc = await pdfLib.PDFDocument.load(pdf.bytes, { updateMetadata: false });
    check(doc.getPageCount() === 1 && doc.getTitle() === 'Attestato di certificazione su blockchain #7', 'One A4 page, title with the certification id');
    check(doc.getCreator() === 'BlockCert' && Math.abs(doc.getModificationDate().getTime() - now.getTime()) < 1000, 'Same metadata as the BlockCert attestation');
    // titolo con caratteri fuori dai font standard (emoji): sostituiti, nessun errore
    check(pdf.bytes.length > 5000, 'Text, QR code and logo drawn (non-WinAnsi characters replaced, no error)');
    const noLogo = await buildAttestationPdf({ data: { ...data, blockNumber: null }, labels, locale: 'en' }, { pdfLib, encode, logoPng: null, now });
    check(Buffer.from(noLogo.bytes.slice(0, 5)).toString() === '%PDF-', 'Without the logo and without the block number the PDF is still built');
    check(encode(data.verifyUrl, { ecc: 'M', border: 0 }).size > 20, 'QR code of the public verification link');
    console.log(`PASS ${checks} attestation PDF checks`);
})().catch((error) => { console.error(error.message); process.exit(1); });
