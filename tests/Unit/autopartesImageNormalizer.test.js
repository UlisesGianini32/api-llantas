import assert from 'node:assert/strict'
import test from 'node:test'

import { computeNormalizedPlacement } from '../../resources/js/lib/autopartesImageNormalizer.js'

test('Normalizer preserves exact aspect ratio without deformation for landscape, portrait, and square images', () => {
    const landscape = computeNormalizedPlacement(1600, 900, 1200, 0.92, 500)
    assert.equal(landscape.valid, true)
    assert.equal(landscape.targetSize, 1200)
    assert.ok(landscape.aspectDrift < 0.005, `Expected near-zero aspect drift, got ${landscape.aspectDrift}`)
    assert.ok(landscape.drawWidth <= 1104 && landscape.drawHeight <= 1104)

    const portrait = computeNormalizedPlacement(800, 1600, 1200, 0.92, 500)
    assert.equal(portrait.valid, true)
    assert.ok(portrait.aspectDrift < 0.005)
    assert.ok(portrait.offsetX > 0)

    const square = computeNormalizedPlacement(1000, 1000, 1200, 0.92, 500)
    assert.equal(square.valid, true)
    assert.equal(square.drawWidth, square.drawHeight)
    assert.equal(square.aspectDrift, 0)
})

test('Normalizer rejects images smaller than minimum Mercado Libre dimension', () => {
    const tiny = computeNormalizedPlacement(320, 240, 1200, 0.92, 500)
    assert.equal(tiny.valid, false)
    assert.equal(tiny.tooSmall, true)
    assert.ok(tiny.reason.includes('500px'))
})
