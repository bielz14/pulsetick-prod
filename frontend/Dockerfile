# syntax=docker/dockerfile:1
# Production edge image "gateway": builds the React app and serves it with nginx,
# which also routes /api/booking -> booking-node, /api -> core-symfony (FastCGI),
# /ws -> realtime-node. The nginx config comes from the "nginxconf" build context
# (docker/nginx, see docker-compose.yml: additional_contexts). Backend addresses are
# runtime settings (BOOKING_UPSTREAMS, CORE_UPSTREAMS, REALTIME_UPSTREAMS), so the same
# image runs on one host or in front of services on other servers.

# ------------------------------------------------------------------ build
FROM node:22-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

# ------------------------------------------------------------------ runtime
FROM nginx:1.27-alpine AS runtime
RUN rm /etc/nginx/conf.d/default.conf
COPY --from=nginxconf nginx.conf /etc/nginx/nginx.conf
COPY --from=nginxconf default.conf /etc/nginx/conf.d/pulsetick.conf
COPY --from=nginxconf fastcgi-core.inc /etc/nginx/conf.d/fastcgi-core.inc
# Generates the upstream blocks from BOOKING_/CORE_/REALTIME_UPSTREAMS at start.
COPY --from=nginxconf --chmod=755 upstreams.sh /docker-entrypoint.d/40-pulsetick-upstreams.sh
COPY --from=build /app/dist /usr/share/nginx/html
# Source maps are built for error tracking uploads, not served to the public.
RUN find /usr/share/nginx/html -name '*.map' -delete
EXPOSE 80
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=5 \
  CMD wget -q -O /dev/null http://127.0.0.1/nginx-health || exit 1
