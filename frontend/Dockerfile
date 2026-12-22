# Stage 1: Angular build
FROM node:24-alpine AS build
WORKDIR /app
COPY package*.json ./
# Retries and long timeouts so slow or unstable networks do not abort the build
RUN npm ci --fetch-retries=10 --fetch-retry-mintimeout=20000 --fetch-retry-maxtimeout=180000 --no-audit --no-fund
COPY . .
RUN npx ng build --configuration production

# Stage 2: sirf static files nginx se serve
FROM nginx:alpine
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist/frontend/browser /usr/share/nginx/html
EXPOSE 80
