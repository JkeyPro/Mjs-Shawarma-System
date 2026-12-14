export function productImageUrl(imagePath) {
  if (typeof imagePath !== 'string' || imagePath.trim() === '') return null

  const filename = imagePath.split('/').pop()
  return filename ? `/api/products/images/${encodeURIComponent(filename)}` : null
}
