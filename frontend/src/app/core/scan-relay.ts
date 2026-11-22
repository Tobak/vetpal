import { Injectable, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Api } from './api';

/** A pairing as the server opened it (App\Services\ScanRelayService::open). */
interface Opened {
  id: number;
  token: string;
  expires_at: string;
}

/** How often the desktop asks for what the phone read: quick enough to feel like a scanner, one indexed read. */
const POLL_MS = 1500;

/**
 * **A phone lent to this desktop as its scanner** [455]. With «one login per
 * account» a phone signed in would put the desktop out, and a desktop's
 * browser seldom reads codes itself (no `BarcodeDetector` on Windows) — so the
 * phone is never signed in. This tab opens a pairing, shows its QR code
 * (`shared/phone-scan-button.ts`), and the phone's page (`pages/phone-scan-page.ts`)
 * sends each code it reads; this polls for them and hands each on as if this
 * tab's own camera had read it.
 *
 * Where a code goes:
 * - a link to one of **this app's own pages** (a cage's card, [449]) opens it here;
 * - else to the scan target open on the page — whatever drew a camera button
 *   last (`shared/barcode-camera.ts` claims itself here, so «Scan the pack»,
 *   a material's barcode and a list's search all take a phone's scan as their
 *   camera's);
 * - else to the global search, which takes it as it takes a scanner's
 *   (`shared/global-search.ts`).
 *
 * The pairing is this **tab's**: another tab of the same session opens its own,
 * and reloading the page ends it (the server replaces it on the next pairing).
 */
@Injectable({ providedIn: 'root' })
export class ScanRelay {
  private api = inject(Api);
  private router = inject(Router);

  /** The open pairing's id and the link its QR code carries; null while none is. */
  readonly pairing = signal<{ id: number; link: string } | null>(null);
  /** A phone has opened the link and is the scanner. */
  readonly phone = signal(false);
  /** The pairing stopped by itself (it ran out, or the session it served ended). */
  readonly ended = signal(false);

  private targets: ((code: string) => void)[] = [];
  private fallback: ((code: string) => void) | null = null;
  private timer = 0;
  private asking = false;

  /**
   * A scan target, for as long as it is on the page: the newest one claimed is
   * the one a scan goes to. Answers the function that lets go.
   */
  claim(take: (code: string) => void): () => void {
    this.targets.push(take);

    return () => {
      this.targets = this.targets.filter(t => t !== take);
    };
  }

  /** Where a scan goes when no target is open: the global search, which is always drawn. */
  setFallback(take: ((code: string) => void) | null): void {
    this.fallback = take;
  }

  async start(): Promise<void> {
    this.stop(false);
    this.ended.set(false);
    const opened = await this.api.post<Opened>('scan-pairings', {}, undefined, true);
    this.pairing.set({ id: opened.id, link: new URL(`phone-scan/${opened.token}`, document.baseURI).href });
    this.timer = window.setInterval(() => this.ask(), POLL_MS);
  }

  /** Stop: the phone's page is told at its next scan that the pairing has ended. */
  stop(tell = true): void {
    window.clearInterval(this.timer);
    const p = this.pairing();
    this.pairing.set(null);
    this.phone.set(false);
    if (p && tell) {
      this.api.delete(`scan-pairings/${p.id}`, {}, true).catch(() => undefined);
    }
  }

  private async ask(): Promise<void> {
    const p = this.pairing();
    // A hidden tab asks nothing; the codes wait on the server (up to its cap) for its return.
    if (!p || this.asking || document.visibilityState !== 'visible') return;
    this.asking = true;
    try {
      const r = await this.api.get<{ phone: boolean; codes: string[] }>(`scan-pairings/${p.id}`, {}, true);
      if (this.pairing()?.id !== p.id) return;
      this.phone.set(r.phone);
      r.codes.forEach(c => this.deliver(c));
    } catch (e) {
      if ((e as { status?: number }).status === 404 && this.pairing()?.id === p.id) {
        this.stop(false);
        this.ended.set(true);
      }
    } finally {
      this.asking = false;
    }
  }

  private deliver(code: string): void {
    const own = document.baseURI;
    if (code.startsWith(own) && !code.slice(own.length).startsWith('phone-scan/')) {
      this.router.navigateByUrl('/' + code.slice(own.length));
      return;
    }
    const take = this.targets[this.targets.length - 1] ?? this.fallback;
    take?.(code);
  }
}
