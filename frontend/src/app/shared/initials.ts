/**
 * The letters in the circle that stands for somebody: two at most, from the
 * first two words of their name — a first and a last name in all four
 * languages — and one where they have given only one word.
 *
 * It was the rail's account alone (`app.ts`) until the clinic's people had a
 * conversation to be told apart in [327]. Two copies of «what stands for a
 * person» would be the thing that drifts: the foot of the rail says the
 * reader is ΔΚ and a message from them has to say ΔΚ as well, or the two are
 * different people to the eye.
 *
 * `[...w][0]` and not `w[0]`: a name may begin with a character JavaScript
 * keeps in two code units, and half of one is not a letter.
 */
export function initialsOf(name: string | null | undefined): string {
  return (name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => [...w][0] ?? '').join('');
}
