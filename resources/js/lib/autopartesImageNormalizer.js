/**
 * PASO 3.5: Normalización de fotografías en el navegador mediante Canvas API ($0 USD).
 *
 * - Conserva estrictamente la relación de aspecto (cero deformación de la pieza).
 * - Centra la imagen sobre lienzo blanco (1200×1200 configurable, ~92% ocupación).
 * - Corrige orientación EXIF vía createImageBitmap({ imageOrientation: 'from-image' }).
 * - Elimina metadatos EXIF/GPS al re-exportar a JPEG limpio.
 * - Detecta imágenes demasiado pequeñas (< minDimension) y calcula SHA-256 para evitar duplicados.
 * - Nunca altera colores, medidas, conexiones, etiquetas ni genera imágenes artificiales.
 */

export function computeNormalizedPlacement(
    srcWidth,
    srcHeight,
    targetSize = 1200,
    productRatio = 0.92,
    minDimension = 500,
) {
    if (!Number.isFinite(srcWidth) || !Number.isFinite(srcHeight) || srcWidth <= 0 || srcHeight <= 0) {
        return { valid: false, reason: 'Dimensiones de imagen inválidas.' }
    }

    const longestSide = Math.max(srcWidth, srcHeight)
    const tooSmall = longestSide < minDimension

    const maxBox = Math.floor(targetSize * Math.min(1, Math.max(0.5, productRatio)))
    const scale = Math.min(maxBox / srcWidth, maxBox / srcHeight)
    const drawWidth = Math.max(1, Math.round(srcWidth * scale))
    const drawHeight = Math.max(1, Math.round(srcHeight * scale))
    const offsetX = Math.floor((targetSize - drawWidth) / 2)
    const offsetY = Math.floor((targetSize - drawHeight) / 2)

    const srcRatio = srcWidth / srcHeight
    const dstRatio = drawWidth / drawHeight
    const aspectDrift = Math.abs(srcRatio - dstRatio) / srcRatio

    return {
        valid: !tooSmall,
        tooSmall,
        reason: tooSmall
            ? `Imagen demasiado pequeña (${srcWidth}×${srcHeight}). Se requieren al menos ${minDimension}px en su lado mayor.`
            : null,
        targetSize,
        drawWidth,
        drawHeight,
        offsetX,
        offsetY,
        aspectDrift,
    }
}

export async function sha256HexFromBlob(blob) {
    const buffer = await blob.arrayBuffer()
    const hashBuffer = await crypto.subtle.digest('SHA-256', buffer)
    return Array.from(new Uint8Array(hashBuffer))
        .map((b) => b.toString(16).padStart(2, '0'))
        .join('')
}

export async function normalizeImageInBrowser(fileOrBlob, options = {}) {
    const targetSize = options.targetSize || 1200
    const productRatio = options.productRatio || 0.92
    const minDimension = options.minDimension || 500
    const jpegQuality = options.jpegQuality || 0.9
    const whiteCanvas = options.whiteCanvas !== false

    const bitmap = await createImageBitmap(fileOrBlob, { imageOrientation: 'from-image' })
    try {
        const placement = computeNormalizedPlacement(bitmap.width, bitmap.height, targetSize, productRatio, minDimension)
        if (!placement.valid) {
            return { ok: false, error: placement.reason, placement }
        }

        const canvas = document.createElement('canvas')
        canvas.width = targetSize
        canvas.height = targetSize
        const ctx = canvas.getContext('2d')

        if (whiteCanvas) {
            ctx.fillStyle = '#FFFFFF'
            ctx.fillRect(0, 0, targetSize, targetSize)
        }

        ctx.imageSmoothingEnabled = true
        ctx.imageSmoothingQuality = 'high'
        ctx.drawImage(
            bitmap,
            placement.offsetX,
            placement.offsetY,
            placement.drawWidth,
            placement.drawHeight,
        )

        const blob = await new Promise((resolve, reject) => {
            canvas.toBlob(
                (result) => (result ? resolve(result) : reject(new Error('No se pudo exportar la imagen normalizada.'))),
                'image/jpeg',
                jpegQuality,
            )
        })

        const sha256 = await sha256HexFromBlob(blob)
        const previewUrl = URL.createObjectURL(blob)

        return {
            ok: true,
            blob,
            previewUrl,
            sha256,
            width: targetSize,
            height: targetSize,
            sizeBytes: blob.size,
            sourceWidth: bitmap.width,
            sourceHeight: bitmap.height,
        }
    } finally {
        bitmap.close?.()
    }
}
