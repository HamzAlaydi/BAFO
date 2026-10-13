import { describe, expect, it } from 'vitest'
import { directionChevron, priceChevron, rankedRowIsBest } from '~/utils/price-chevron'

/** FEEDBACK_R1 §13.1–§13.2 (D-R1-10): the logo chevrons on the direction chip and next to prices. */
describe('logo chevrons', () => {
  it('follows the rule table for prices', () => {
    expect(priceChevron('tender', true)).toEqual({ shape: 'down', tone: 'green' })
    expect(priceChevron('tender', false)).toEqual({ shape: 'up', tone: 'red' })
    expect(priceChevron('auction', true)).toEqual({ shape: 'up', tone: 'green' })
    expect(priceChevron('auction', false)).toEqual({ shape: 'down', tone: 'red' })
    expect(priceChevron('tender', null)).toBeNull()
    expect(priceChevron('auction', undefined)).toBeNull()
  })

  it('uses green down for a tender chip and red up for an auction chip', () => {
    expect(directionChevron('tender')).toEqual({ shape: 'down', tone: 'green' })
    expect(directionChevron('auction')).toEqual({ shape: 'up', tone: 'red' })
  })

  it('marks rank 1 as the best price and shows nothing without a visible amount', () => {
    expect(rankedRowIsBest(1, 9_800_000)).toBe(true)
    expect(rankedRowIsBest(2, 9_900_000)).toBe(false)
    expect(rankedRowIsBest(1, null)).toBeNull()
    expect(rankedRowIsBest(null, 100)).toBeNull()
  })
})
