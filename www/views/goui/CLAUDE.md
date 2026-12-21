# GOUI in GroupOffice

GOUI's own conventions, like running and writing its tests, are in `goui/CLAUDE.md` of the GOUI submodule.

- In GroupOffice, mocha, tsx, chai and jsdom are installed in `www/node_modules` through the npm workspaces. Run GOUI's tests from `www/views/goui/goui` with `npm test`, or `../../../node_modules/.bin/mocha`.
