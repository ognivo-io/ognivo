export function interpolate(text: string, params?: Record<string, string | number>): string {
  if (!params) return text;
  // longest keys first so `:countries` is replaced before `:count`
  for (const k of Object.keys(params).sort((a, b) => b.length - a.length)) {
    const val = String(params[k]);
    text = text.split(`{${k}}`).join(val).split(`:${k}`).join(val);
  }
  return text;
}
