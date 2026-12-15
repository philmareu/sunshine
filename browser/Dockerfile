# The machine Sunshine's browser runs on when it isn't Sunshine's own server: Node, Playwright and the Chromium it
# drives, with server.mjs answering Sunshine's requests to show a page (app/Ai/PageBrowser.php, with BROWSER_URL set).
#
# Built, tested and deployed to Fly.io by .github/workflows/browser.yml whenever this folder changes on production.
# By hand, from this folder: fly deploy --ha=false
FROM node:26-trixie-slim

ENV NODE_ENV=production \
    PLAYWRIGHT_BROWSERS_PATH=/ms-playwright \
    PORT=8080

WORKDIR /browser

# The packages first, so a change to the scripts doesn't fetch Chromium again. Only the headless shell is fetched,
# which is the Chromium render.mjs starts.
COPY package.json package-lock.json ./
RUN npm ci --audit false --fund false \
    && npx playwright install --with-deps --only-shell chromium \
    && rm -rf /var/lib/apt/lists/* /root/.npm

COPY render.mjs server.mjs ./

# Pages from the web are shown here, so not as root.
USER node

EXPOSE 8080
CMD ["node", "server.mjs"]
