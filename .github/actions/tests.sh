#!/bin/bash

set -e

npx cypress run  --headless --browser electron  --config '{"specPattern":["plugins/blocks/mostRead/cypress/tests/functional/*.cy.js"]}'
