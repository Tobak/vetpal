import { FOLD_MS } from '../core/fold';

/** The answer moving now, and which way — a second press turns it round from where it is. */
const moving = new WeakMap<HTMLElement, { anim: Animation; shutting: boolean }>();

/**
 * **A `<details>` that eases open and shut** rather than appearing — the FAQ
 * (pages/faq-page.ts) and the portal's help (portal/portal-help-page.ts), each
 * a list of questions that opens only the one asked. Bound to the
 * `<summary>`'s click; the content is the one `.faq-answer` inside.
 *
 * The <details> is opened first and its answer grown from where it stands to
 * its height, or shrunk to nothing before the <details> is closed, over the
 * rail's `--fold-ms` (core/fold.ts). The browser's own toggle is kept wherever
 * nothing moves — reduced motion, or a <details> opened by find-in-page,
 * which never comes through here. `.faq-answer.moving` clips it while it moves.
 */
export function foldDetails(event: MouseEvent): void {
  const details = (event.currentTarget as HTMLElement).parentElement as HTMLDetailsElement;
  const body = details.querySelector<HTMLElement>('.faq-answer');
  if (!body || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  event.preventDefault();

  const running = moving.get(body);
  const opening = running ? running.shutting : !details.open;
  const from = details.open ? body.getBoundingClientRect().height : 0;
  running?.anim.cancel();

  details.open = true;
  const to = opening ? body.scrollHeight : 0;
  body.classList.add('moving');
  const anim = body.animate(
    [{ height: `${from}px`, opacity: opening ? 0 : 1 }, { height: `${to}px`, opacity: opening ? 1 : 0 }],
    { duration: FOLD_MS(), easing: 'ease' },
  );
  moving.set(body, { anim, shutting: !opening });
  anim.onfinish = () => {
    moving.delete(body);
    body.classList.remove('moving');
    if (!opening) details.open = false;
  };
}
