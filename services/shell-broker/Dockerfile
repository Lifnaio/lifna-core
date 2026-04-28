FROM node:20-bookworm-slim

# node-pty needs build tools at install time only.
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 make g++ ca-certificates docker.io \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund

COPY server.js ./

# Drop build deps to keep the image small. Keep docker.io since we need the CLI to
# `docker exec` into tenant containers (the docker socket is mounted from the host).
RUN apt-get purge -y python3 make g++ \
 && apt-get autoremove -y \
 && rm -rf /var/lib/apt/lists/*

EXPOSE 9223

USER node

CMD ["node", "server.js"]
