# syntax=docker/dockerfile:1
# `web`: nginx serving the built frontend and passing /api, /sanctum and /up to `app`.
# Built from frontend/; its nginx.conf is mounted by docker-compose.yml.

FROM node:22-bookworm-slim AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# docker-compose.yml passes 1: the dev pages and the flow wireframes open on the stack (conventions C6).
# Unset by default, so a plain build has neither.
ARG VITE_SHOW_DEV_PAGES=
RUN VITE_SHOW_DEV_PAGES=$VITE_SHOW_DEV_PAGES npm run build

# Runs as an unprivileged user and listens on 8080.
FROM nginxinc/nginx-unprivileged:1.28-alpine
COPY --from=build /app/dist /usr/share/nginx/html
EXPOSE 8080
