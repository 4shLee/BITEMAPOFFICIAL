# syntax=docker/dockerfile:1

# =============================================================================
# Stage "build"  -  Compiles static React SPA assets via Vite for production.
# =============================================================================
FROM node:24-alpine AS build
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .

ARG VITE_API_BASE_URL=/api
ARG VITE_APP_NAME=BITEMAP
ENV VITE_API_BASE_URL=$VITE_API_BASE_URL \
    VITE_APP_NAME=$VITE_APP_NAME

RUN npm run build

# =============================================================================
# Stage "production"  -  Serves compiled static assets via Nginx.
# Selected explicitly by compose.prod.yml with `target: production` (which
# also mounts web/nginx.prod.conf for /api and /up reverse proxying).
# =============================================================================
FROM nginx:alpine AS production
COPY --from=build /app/dist /usr/share/nginx/html
RUN printf '%s\n' \
    'server {' \
    '    listen 80;' \
    '    server_tokens off;' \
    '    root /usr/share/nginx/html;' \
    '    index index.html;' \
    '    location / {' \
    '        try_files $uri $uri/ /index.html;' \
    '    }' \
    '}' > /etc/nginx/conf.d/default.conf
EXPOSE 80
CMD ["nginx", "-g", "daemon off;"]

# =============================================================================
# Stage "dev"  -  LOCAL DOCKER COMPOSE ONLY (LAST stage = default build target).
# Preserves docker-compose.yml behavior without requiring a target override.
# =============================================================================
FROM node:24-alpine AS dev
WORKDIR /app
COPY package*.json ./
RUN npm install
COPY . .
EXPOSE 5173
CMD ["npm", "run", "dev", "--", "--host"]
