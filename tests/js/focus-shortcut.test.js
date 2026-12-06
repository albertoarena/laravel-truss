import { describe, it, expect } from 'vitest';
import { isFocusShortcut } from '../../resources/js/focus-combobox.js';

// Cmd-K (macOS) or Ctrl-K (everywhere else) jumps to the Focus picker. The
// predicate is kept DOM-free so the key matrix is tested here; truss.js wires it
// to a document keydown listener.

const key = (overrides) => ({ key: 'k', metaKey: false, ctrlKey: false, altKey: false, shiftKey: false, isComposing: false, ...overrides });

describe('isFocusShortcut', () => {
  it('accepts Cmd-K and Ctrl-K', () => {
    expect(isFocusShortcut(key({ metaKey: true }))).toBe(true);
    expect(isFocusShortcut(key({ ctrlKey: true }))).toBe(true);
  });

  it('accepts an upper-case K, as caps lock sends it', () => {
    expect(isFocusShortcut(key({ key: 'K', ctrlKey: true }))).toBe(true);
  });

  it('ignores a bare K, so typing a table name is never hijacked', () => {
    expect(isFocusShortcut(key())).toBe(false);
  });

  it('ignores Shift and Alt variants, which belong to the browser or the OS', () => {
    expect(isFocusShortcut(key({ metaKey: true, shiftKey: true }))).toBe(false);
    expect(isFocusShortcut(key({ ctrlKey: true, altKey: true }))).toBe(false);
  });

  it('ignores other keys with the modifier', () => {
    expect(isFocusShortcut(key({ key: 'j', metaKey: true }))).toBe(false);
  });

  it('ignores a key pressed during IME composition', () => {
    expect(isFocusShortcut(key({ metaKey: true, isComposing: true }))).toBe(false);
  });
});
