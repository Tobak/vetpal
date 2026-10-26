/**
 * Offer a just-used email and password to the browser's password manager,
 * which asks the user whether to save (or update) them. VetPal signs in
 * without reloading the page, which browsers' own guesswork often misses;
 * the Credential Management API tells them outright. Where it isn't
 * available (Firefox, Safari; or a page that isn't https / localhost) the
 * forms' autocomplete and name attributes are what the browser goes by.
 * Never fails: saving is the browser's and the user's choice.
 */
export async function offerToSavePassword(email: string, password: string, name?: string): Promise<void> {
  const PasswordCredential = (window as unknown as { PasswordCredential?: new (data: { id: string; password: string; name?: string }) => Credential }).PasswordCredential;
  if (!PasswordCredential || !navigator.credentials?.store || !email || !password) {
    return;
  }
  try {
    await navigator.credentials.store(new PasswordCredential({ id: email, password, name }));
  } catch {
    // Declined, blocked by a policy, or not allowed here: nothing to do.
  }
}
