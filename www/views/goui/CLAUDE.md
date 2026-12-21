# GOUI tests

## Running tests

Run mocha on the host from `www/views/goui/goui` with `npm test`, or `../../../node_modules/.bin/mocha` (mocha, tsx, chai and jsdom are installed in `www/node_modules`). `.mocharc.json` there sets up jsdom and always loads every file in `tests/`, so a path argument doesn't limit the run. Pick tests with `--grep <describe or it text>`. Running one file first fails with `Collection is not a constructor` because of the import order, also for existing tests.

## Writing tests

- Tests are mocha with chai's `expect`, in `www/views/goui/goui/tests/lib/`, mirroring `script/`: `script/util/Format.ts` is tested in `tests/lib/util/Format.ts`. Group tests with `describe()` per class and method and write `it()` texts as behaviour ("Decodes entities").
- Import the source with a `.js` extension (`../../../script/util/Format.js`), like the existing tests.
- Tests run in jsdom, not a browser. jsdom-global doesn't expose every browser global (`DOMParser` is missing), and jsdom doesn't load images or run `onerror`, so a test can't prove that an XSS payload doesn't run. Check that in a real browser, e.g. headless Chrome with `--dump-dom`, and test the output (text, elements, attributes) in mocha.
- Run `npx tsc --noEmit` in the `goui` folder as well; mocha (through tsx) doesn't check types.

## Components

- `cls` replaces a fieldset's default `flow` class instead of adding to it. Write `flow` with the other classes, like `fieldset({cls: "flow scroll"})`, unless the fieldset gets another layout such as `vbox`. A form has no default layout class.
