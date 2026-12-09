import { PDFDocument } from 'pdf-lib';

const A4_WIDTH = 595.28;
const A4_HEIGHT = 841.89;
const PAGE_MARGIN = 28;

function isPdfFile(file) {
  return file.type === 'application/pdf' || /\.pdf$/i.test(file.name || '');
}

function isJpegFile(file) {
  return file.type === 'image/jpeg' || file.type === 'image/jpg' || /\.jpe?g$/i.test(file.name || '');
}

function isPngFile(file) {
  return file.type === 'image/png' || /\.png$/i.test(file.name || '');
}

async function rasterImageToPngBytes(file) {
  const objectUrl = URL.createObjectURL(file);
  try {
    const img = await new Promise((resolve, reject) => {
      const el = new Image();
      el.onload = () => resolve(el);
      el.onerror = () => reject(new Error(`Gambar ${file.name} tidak dapat dibaca.`));
      el.src = objectUrl;
    });

    const canvas = document.createElement('canvas');
    canvas.width = img.naturalWidth || img.width;
    canvas.height = img.naturalHeight || img.height;
    const ctx = canvas.getContext('2d');
    if (!ctx) {
      throw new Error('Browser tidak mendukung konversi gambar ke PDF.');
    }
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0);

    const blob = await new Promise((resolve, reject) => {
      canvas.toBlob(
        (result) => (result ? resolve(result) : reject(new Error(`Gagal mengonversi ${file.name} ke PNG.`))),
        'image/png'
      );
    });

    return new Uint8Array(await blob.arrayBuffer());
  } finally {
    URL.revokeObjectURL(objectUrl);
  }
}

async function appendImagePage(mergedPdf, file) {
  let embeddedImage;

  if (isJpegFile(file)) {
    const bytes = new Uint8Array(await file.arrayBuffer());
    embeddedImage = await mergedPdf.embedJpg(bytes);
  } else if (isPngFile(file)) {
    const bytes = new Uint8Array(await file.arrayBuffer());
    embeddedImage = await mergedPdf.embedPng(bytes);
  } else {
    const pngBytes = await rasterImageToPngBytes(file);
    embeddedImage = await mergedPdf.embedPng(pngBytes);
  }

  const page = mergedPdf.addPage([A4_WIDTH, A4_HEIGHT]);
  const maxWidth = A4_WIDTH - PAGE_MARGIN * 2;
  const maxHeight = A4_HEIGHT - PAGE_MARGIN * 2;
  const scale = Math.min(maxWidth / embeddedImage.width, maxHeight / embeddedImage.height, 1);

  const drawWidth = embeddedImage.width * scale;
  const drawHeight = embeddedImage.height * scale;
  const x = (A4_WIDTH - drawWidth) / 2;
  const y = (A4_HEIGHT - drawHeight) / 2;

  page.drawImage(embeddedImage, { x, y, width: drawWidth, height: drawHeight });
}

/**
 * Merge multiple uploaded files (PDF and/or JPG/PNG/WEBP images) into a single PDF File in order.
 *
 * @param {File[]} files
 * @param {string} outputFilename
 * @returns {Promise<File>}
 */
export async function mergeDocumentsToPdf(files, outputFilename = 'CN_PKP.pdf') {
  const validFiles = files.filter(Boolean);
  if (validFiles.length === 0) {
    throw new Error('Tidak ada dokumen yang akan digabungkan.');
  }

  const mergedPdf = await PDFDocument.create();

  for (const file of validFiles) {
    if (isPdfFile(file)) {
      const bytes = new Uint8Array(await file.arrayBuffer());
      const srcPdf = await PDFDocument.load(bytes, { ignoreEncryption: true });
      const copiedPages = await mergedPdf.copyPages(srcPdf, srcPdf.getPageIndices());
      copiedPages.forEach((page) => mergedPdf.addPage(page));
    } else {
      await appendImagePage(mergedPdf, file);
    }
  }

  const pdfBytes = await mergedPdf.save();

  return new File([pdfBytes], outputFilename, { type: 'application/pdf' });
}
