FROM node:24-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends chromium xvfb x11vnc novnc websockify fonts-noto-core fonts-noto-color-emoji ca-certificates \
 && rm -rf /var/lib/apt/lists/* && mkdir /profile /login && chown node:node /profile /login && chmod 700 /profile /login
WORKDIR /service
COPY package*.json ./
RUN npm ci --omit=dev --ignore-scripts
COPY server.mjs sender.mjs login.mjs *.sh ./
ENV DISPLAY=:99 CHROME_PATH=/usr/bin/chromium
USER node
CMD ["sh", "run.sh"]
