import type { Direction } from '~/types/api/competitions'

/**
 * The logo chevron next to a price (FEEDBACK_R1 §13.2, D-R1-10): the best price gets the green
 * chevron pointing the winning way (down in a tender, up in an auction); every other price the red
 * chevron pointing the other way. `isBest = null` (the viewer does not know) shows nothing.
 *
 * | direction | best        | other     |
 * |-----------|-------------|-----------|
 * | tender    | green down  | red up    |
 * | auction   | green up    | red down  |
 */
export interface PriceChevronSpec {
  shape: 'down' | 'up'
  tone: 'green' | 'red'
}

export function priceChevron(direction: Direction, isBest: boolean | null | undefined): PriceChevronSpec | null {
  if (isBest === null || isBest === undefined) return null
  const winning: 'down' | 'up' = direction === 'tender' ? 'down' : 'up'
  if (isBest) return { shape: winning, tone: 'green' }
  return { shape: winning === 'down' ? 'up' : 'down', tone: 'red' }
}

/** The direction chip glyph (FEEDBACK_R1 §13.1): tender green down, auction red up. */
export function directionChevron(direction: Direction): PriceChevronSpec {
  return direction === 'tender' ? { shape: 'down', tone: 'green' } : { shape: 'up', tone: 'red' }
}

/**
 * `isBest` for a ranked row: rank 1 is the best price, any other ranked price is not; a row without a
 * visible amount (sealed, blind, no offer) shows no chevron.
 */
export function rankedRowIsBest(rank: number | null | undefined, amountMinor: number | null | undefined): boolean | null {
  if (amountMinor === null || amountMinor === undefined || rank === null || rank === undefined) return null
  return rank === 1
}
