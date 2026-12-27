/**
 * `GET /healthz`: liveness for the load balancer target group and the container health check
 * (infra/aws/ENV_CONTRACT.md). Answers from the Nitro server alone: no page render, no API call, so a
 * slow or failing API never takes the web tasks out of service.
 */
export default defineEventHandler((event) => {
  setHeader(event, 'Content-Type', 'text/plain; charset=utf-8')
  setHeader(event, 'Cache-Control', 'no-store')
  return 'ok'
})
