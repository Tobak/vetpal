import { bootstrapApplication } from '@angular/platform-browser';
import { appConfig } from './app/app.config';
import { App } from './app/app';
import { startTheme } from './app/core/theme';

// Before anything is drawn: the stylesheet follows the machine on its own
// (prefers-color-scheme), so this is only here to carry an explicit choice
// and to tell Bootstrap, which has no auto of its own.
startTheme();

bootstrapApplication(App, appConfig)
  .catch((err) => console.error(err));
