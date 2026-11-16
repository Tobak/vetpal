/**
 * Greeklish — Greek written on an English keyboard: «louna» is Λούνα,
 * «papadopoulou» is Παπαδοπούλου, «thiliko» is Θηλυκό.
 *
 * The keyboard is in whatever layout the last thing left it in, so half of
 * what is typed into a box is Latin letters. The server answers the search
 * box and every list that way (App\Support\Greeklish), and this is the same
 * table for the one box the server never sees: a dropdown, which filters the
 * options it was handed as you type (shared/combobox.ts).
 *
 * What it makes is a **pattern** and not a translation: one Latin letter can
 * be any of several Greek ones (`o` is ο or ω, `i` is ι, η, υ, ει or οι) and
 * one Greek sound several Latin ones (`b` is β or μπ, `th` is θ), so there is
 * no single Greek word to look for — there is a shape. It is asked **beside**
 * the plain match and never instead of it, so nothing that used to be offered
 * stops being offered, and typed Greek never meets this at all.
 *
 * The table is the server's, letter for letter, and the two have to be changed
 * together. Only the last step differs: here the text is matched after
 * `fold()` (core/i18n.ts) has lowercased it and taken its accents off, so the
 * accented forms are not written into the pattern — the final sigma is, since
 * folding leaves ς alone.
 */

/** At least this many Latin letters before anything is looked for: a single `i` is ι, η, υ, ει or οι — most of a list. */
const MIN_LETTERS = 2;

/** Past this many characters nothing is translated: nobody picks an option by forty letters of its name. */
const MAX_LENGTH = 40;

/** What one Latin letter can be in Greek. Several are a Greek pair on their own — `b` is μπ as often as β — which is why these are strings. */
const LETTERS: Record<string, string[]> = {
  a: ['α'],
  b: ['β', 'μπ'],
  c: ['κ', 'σ'],
  d: ['δ', 'ντ'],
  e: ['ε', 'αι'],
  f: ['φ'],
  g: ['γ', 'γκ', 'γγ'],
  h: ['η', 'χ'],
  i: ['ι', 'η', 'υ', 'ει', 'οι'],
  j: ['τζ'],
  k: ['κ'],
  l: ['λ'],
  m: ['μ'],
  n: ['ν'],
  o: ['ο', 'ω'],
  p: ['π'],
  q: ['κ'],
  r: ['ρ'],
  s: ['σ'],
  t: ['τ'],
  u: ['υ', 'ου'],
  v: ['β'],
  w: ['ω', 'ο'],
  x: ['ξ', 'χ'],
  y: ['υ', 'ι', 'γ', 'η'],
  z: ['ζ'],
};

/**
 * The Latin pairs whose Greek is **not** their two letters' Greek one after
 * the other: `th` is θ and not τ+η, `ps` is ψ, `av` the αυ of «Σταύρος» and
 * `ef` the ευ of «Ελευθερία». The pairs that *are* their letters one after the
 * other (`mp` for μπ, `ou` for ου, `ts` for τσ) are deliberately absent: they
 * come out right from LETTERS alone.
 */
const PAIRS: Record<string, string[]> = {
  th: ['θ'],
  ch: ['χ'],
  kh: ['χ'],
  ph: ['φ'],
  ps: ['ψ'],
  ks: ['ξ'],
  gh: ['γ'],
  av: ['αυ'],
  af: ['αυ'],
  ev: ['ευ'],
  ef: ['ευ'],
  mb: ['μπ'],
  nd: ['ντ'],
  dz: ['τζ'],
  ng: ['γγ', 'γκ'],
  nk: ['γκ'],
};

/** The regular-expression characters escaped in anything typed that is not a letter. */
const SYNTAX = '\\^$.[]|()?*+{}/';

/**
 * The Greek shape of what was typed, to test against text `fold()` has been
 * through — or null when there is nothing to translate: a query with a Greek
 * letter already in it, one with fewer than MIN_LETTERS Latin letters, or one
 * longer than MAX_LENGTH.
 */
export function greeklish(typed: string): RegExp | null {
  const q = typed.trim().toLowerCase();
  if (!q || q.length > MAX_LENGTH || /\p{Script=Greek}/u.test(q) || (q.match(/[a-z]/g) ?? []).length < MIN_LETTERS) {
    return null;
  }
  const letters = [...q];
  let pattern = '';
  for (let i = 0; i < letters.length; i++) {
    const letter = letters[i];
    if (!LETTERS[letter]) {
      pattern += SYNTAX.includes(letter) ? '\\' + letter : letter;
      continue;
    }
    const next = letters[i + 1] ?? '';
    const pair = LETTERS[next] ? PAIRS[letter + next] : undefined;
    if (pair) {
      // Its own reading and the letter-by-letter one: taking two letters must
      // never lose what one letter and then the next would have found.
      pattern += group([...pair, ...both(LETTERS[letter], LETTERS[next])]);
      i++;
      continue;
    }
    pattern += group(LETTERS[letter]);
  }
  return new RegExp(pattern);
}

/** Every Greek reading of two letters, the first followed by the second. */
function both(first: string[], second: string[]): string[] {
  return first.flatMap(a => second.map(b => a + b));
}

/**
 * The alternatives as one group — `(?:ο|ω)`, and a single alternative with no
 * `(?:)` around it, which is most of them. Accents are not written out (the
 * text was folded), but the final sigma is: folding leaves ς as it is.
 */
function group(alternatives: string[]): string {
  const written = [...new Set(alternatives)].map(a => a.replace(/σ/g, '[σς]'));
  return written.length === 1 ? written[0] : `(?:${written.join('|')})`;
}
