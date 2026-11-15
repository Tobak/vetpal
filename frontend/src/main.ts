import { bootstrapApplication } from '@angular/platform-browser';
import { appConfig } from './app/app.config';
import { App } from './app/app';
import { startTheme } from './app/core/theme';

// Before anything is drawn: the stylesheet is light with no attribute on it,
// so this is what carries the reader's choice of dark over from the last
// visit — and what tells Bootstrap, whose components read an attribute of
// their own.
startTheme();

bootstrapApplication(App, appConfig)
  .catch((err) => console.error(err));
