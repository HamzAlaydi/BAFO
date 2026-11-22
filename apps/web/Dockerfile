# BAFO web (Nuxt 4 SSR) production image: ECS Fargate, linux/arm64 (infra/aws/ENV_CONTRACT.md).
# Built in CodeBuild with the context apps/web: scripts/aws/remote-build.sh web [--push].
# Nothing host-specific is baked in: NUXT_PUBLIC_* are read when the container starts (WEB-ENV in the
# contract). The hosted demo keeps building on Vercel from the same sources without this file.
#
# Node 24 LTS: the version the app is developed and tested on, and the last line that still ships
# corepack (pnpm comes from the `packageManager` field). Pin a patch with --build-arg NODE_VERSION=24.x.y.
ARG NODE_VERSION=24

FROM public.ecr.aws/docker/library/node:${NODE_VERSION}-bookworm-slim AS build
ENV CI=true \
    COREPACK_ENABLE_DOWNLOAD_PROMPT=0 \
    NUXT_TELEMETRY_DISABLED=1
WORKDIR /app

# pnpm at the exact version of package.json `packageManager`, then the store from the lockfile alone
# (a layer that survives source changes).
COPY package.json pnpm-lock.yaml ./
RUN corepack enable && corepack install && pnpm --version
RUN pnpm fetch

COPY . .
# Full install (dev dependencies are build tools), offline from the store; `postinstall` runs `nuxt prepare`.
RUN pnpm install --frozen-lockfile --offline
# The node-server preset is chosen here, not in nuxt.config, so Vercel keeps its own preset.
RUN NITRO_PRESET=node-server pnpm build


FROM public.ecr.aws/docker/library/node:${NODE_VERSION}-bookworm-slim AS runtime
# BAFO_STRICT_RUNTIME_CONFIG: a missing, non-https or localhost NUXT_PUBLIC_* stops the server at start
# (server/plugins/web-runtime.ts), so a bad task definition rolls back instead of going live.
ENV NODE_ENV=production \
    HOST=0.0.0.0 \
    PORT=3000 \
    NUXT_TELEMETRY_DISABLED=1 \
    BAFO_STRICT_RUNTIME_CONFIG=1
WORKDIR /app

# `.output` is self-contained (server bundle with its traced node_modules, and the public assets).
# Owned by root, read-only for the `node` user that runs it.
COPY --from=build /app/.output ./.output

USER node
EXPOSE 3000

# Docker/compose only; ECS uses the target group (GET /healthz) or the task definition's own check.
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD ["node", "-e", "fetch('http://127.0.0.1:'+(process.env.PORT||3000)+'/healthz').then(r=>process.exit(r.ok?0:1),()=>process.exit(1))"]

# Exec form: node is PID 1 and receives SIGTERM; Nitro drains in-flight requests (NITRO_SHUTDOWN_TIMEOUT,
# default 30 s) before exiting.
CMD ["node", ".output/server/index.mjs"]
