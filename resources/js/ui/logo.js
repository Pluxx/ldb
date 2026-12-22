/**
 * The LDB mark: an L (first column and last row of a table) that holds two records.
 * Drawn on a 28 px grid, so it is sharp at 28 and 56 px. resources/favicon.svg is the same drawing.
 * @module ui/logo
 */
import { s } from './dom.js';

/**
 * @param {string} className  size classes
 * @returns {SVGElement} decorative; the name stands next to it or on the link around it
 */
export function logo(className) {
  return s('svg', { viewBox: '0 0 28 28', class: `shrink-0 ${className}`, 'aria-hidden': 'true', focusable: 'false' },
    s('path', { d: 'M0 0h28v28H0z', fill: 'var(--o-accent-fill)' }),
    s('path', { d: 'M6 6h4v12h12v4H6z', fill: '#fff' }),
    s('path', { d: 'M12 6h10v4H12zM12 12h10v4H12z', fill: '#f0b4ba' }));
}
