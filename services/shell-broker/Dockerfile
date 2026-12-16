# ECR Public mirrors Docker's official images; Docker Hub refuses CI pulls from shared runner IPs.
FROM public.ecr.aws/docker/library/docker:27.3.1-cli AS docker-cli
FROM public.ecr.aws/docker/library/node:20-bookworm-slim

# node-pty needs build tools at install time only.
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 make g++ ca-certificates \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev --no-audit --no-fund

COPY --chown=node:node server.js ./
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker

# Match the Docker CLI used in DDEV, with API negotiation for the host daemon.
# Drop build dependencies after node-pty has compiled.
RUN apt-get purge -y python3 make g++ \
 && apt-get autoremove -y \
 && rm -rf /var/lib/apt/lists/*

EXPOSE 9223

USER node

CMD ["node", "server.js"]
