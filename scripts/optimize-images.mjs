import sharp from 'sharp';

const webpImages = [
  { input: 'assets/images/Servicio1.jpeg', output: 'assets/images/Servicio1.webp', width: 1400, quality: 78 },
  { input: 'assets/images/Servicio2.jpeg', output: 'assets/images/Servicio2.webp', width: 1000, quality: 78 },
  { input: 'assets/logos/aventaris-logo.png', output: 'assets/logos/aventaris-logo.webp', width: 320, quality: 88 },
  { input: 'assets/logos/aventaris-logo-footer.png', output: 'assets/logos/aventaris-logo-footer.webp', width: 320, quality: 88 },
  { input: 'assets/logos/logo-chilecompra-original.png', output: 'assets/logos/logo-chilecompra.webp', width: 300, quality: 86 },
  { input: 'assets/logos/ic_sello-mujer.png', output: 'assets/logos/ic_sello-mujer.webp', width: 128, quality: 86 },
];

for (const image of webpImages) {
  const result = await sharp(image.input)
    .resize({ width: image.width, withoutEnlargement: true })
    .webp({ quality: image.quality, effort: 6, alphaQuality: 90 })
    .toFile(image.output);
  console.log(`${image.output}: ${result.width}x${result.height}, ${result.size} bytes`);
}

const icon = await sharp('assets/logos/aventaris-icono.png')
  .trim()
  .resize({ width: 180, height: 180, fit: 'contain', background: { r: 255, g: 255, b: 255, alpha: 0 } })
  .png({ compressionLevel: 9, palette: true, quality: 90 })
  .toFile('assets/logos/aventaris-icono-180.png');
console.log(`assets/logos/aventaris-icono-180.png: ${icon.width}x${icon.height}, ${icon.size} bytes`);
