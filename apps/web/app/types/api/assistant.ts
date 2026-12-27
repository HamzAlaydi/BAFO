/** A turn of the visible transcript sent back with each message (text only). */
export interface HelpAssistantTurn {
  role: 'user' | 'assistant'
  content: string
}

/** `POST /assistant/messages` → `data`. */
export interface HelpAssistantReply {
  reply: string
  /** How the server answered: as the signed-in customer (with their data) or as a visitor. */
  mode: 'customer' | 'visitor'
}
