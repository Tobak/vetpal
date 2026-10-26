/**
 * Offer a just-used email and password to the browser's password manager,
 * which asks the user whether to save (or update) them. VetPal signs in
 * without reloading the page, which browsers' own guesswork often misses;
 * the Credential Management API tells them outright. Where it isn't
 * available (Firefox, Safari; or a page that isn't https / localhost) the
 * forms' autocomplete and name attributes are what the browser goes by.
 * Never fails: saving is the browser's and the user's choice.
 *
 * Answers whether the browser was told outright. True also means this page has
 * to stay: the bar asking whether to save belongs to the document it was asked
 * from. False means the browser was left to its own guesswork, which wants the
 * opposite — the page going away with its fields filled in.
 */
export async function offerToSavePassword(email: string, password: string, name?: string): Promise<boolean> {
  const PasswordCredential = (window as unknown as { PasswordCredential?: new (data: { id: string; password: string; name?: string }) => Credential }).PasswordCredential;
  if (!PasswordCredential || !navigator.credentials?.store || !email || !password) {
    return false;
  }
  try {
    await navigator.credentials.store(new PasswordCredential({ id: email, password, name }));
    return true;
  } catch {
    // Declined, blocked by a policy, or not allowed here: nothing to do.
    return false;
  }
}
