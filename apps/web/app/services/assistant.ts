import type { ApiResponse } from '~/types/api/common'
import type { HelpAssistantReply, HelpAssistantTurn } from '~/types/api/assistant'

/**
 * «مساعد بافو» (Assistant module, API `POST /assistant/messages`): the message, the visible
 * transcript before it and the page path. Guest-tolerant. One answer may need several model calls,
 * so the timeout is longer than the client default (30 s): the server gives up after 45 s and
 * CloudFront after 60 s.
 */
export async function sendHelpAssistantMessage(body: { message: string, history: HelpAssistantTurn[], page?: string }): Promise<HelpAssistantReply> {
  const response = await useApi()<ApiResponse<HelpAssistantReply>>('/assistant/messages', { method: 'POST', body, timeout: 55_000 })
  return response.data
}
