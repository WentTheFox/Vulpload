let messages: Record<string, string> = {};

export function setMessages(next: Record<string, string>): void {
  messages = next;
}

/** Looks up a UI string; `:name` placeholders are replaced from `params`. Unknown keys render as the key itself. */
export function t(key: string, params: Record<string, string | number> = {}): string {
  let text = messages[key] ?? key;
  Object.entries(params).forEach(([name, value]) => {
    text = text.replace(new RegExp(`:${name}\\b`, 'g'), String(value));
  });
  return text;
}
