FROM node:26-alpine

ENV NODE_OPTIONS="--max-old-space-size=128"

WORKDIR /app

COPY --chown=node:node package*.json ./
RUN npm ci --omit=dev

COPY --chown=node:node server.js ./
COPY --chown=node:node src ./src

USER node

EXPOSE 8085

HEALTHCHECK --interval=10s --timeout=5s --start-period=5s --retries=3 \
  CMD wget --no-verbose --tries=1 --spider http://127.0.0.1:8085/health || exit 1

CMD ["node", "server.js"]
