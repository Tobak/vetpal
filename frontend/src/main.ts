import { bootstrapApplication } from '@angular/platform-browser';
import { appConfig } from './app/app.config';
import { App } from './app/app';
import { startTheme } from './app/core/theme';
import { startLoginAddress } from './app/core/login-address';
import { initialLang, loadDictionary } from './app/core/i18n';

// Before anything is drawn: the stylesheet is light with no attribute on it,
// so this is what carries the reader's choice of dark over from the last
// visit — and what tells Bootstrap, whose components read an attribute of
// their own.
startTheme();
// And whether this is a login screen, whose green the start-up screen wears [368].
startLoginAddress();

// The other thing that has to be in hand before the first frame: this
// language's dictionary, which is a chunk of its own so that a clinic fetches
// one and not three (core/i18n.ts). t() is synchronous, so waiting here is
// what keeps a Greek clinic from reading an English frame of the app; it never
// rejects, an unreachable dictionary leaving the app in English.
loadDictionary(initialLang())
  .then(() => bootstrapApplication(App, appConfig))
  .catch((err) => console.error(err));
