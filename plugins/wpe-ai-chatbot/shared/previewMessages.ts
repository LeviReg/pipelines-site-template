export const PREVIEW_QUERY_PARAM = "wpe_ai_chatbot_preview" as const;

/**
 * Sent by the widget, inside the preview iframe, once it has registered its
 * preview listeners and injected its own default styles. The admin waits for
 * this signal before (re)sending preview overrides via postMessage.
 */
export const PREVIEW_READY_MESSAGE_TYPE = "WPE_CHATBOT_PREVIEW_READY" as const;

export interface PreviewReadyMessage {
  type: typeof PREVIEW_READY_MESSAGE_TYPE;
}

export function isPreviewMode(): boolean {
  if (typeof window === "undefined") return false;
  // Structural read: the Window augmentation lives in widget types, which admin doesn't compile.
  const win = window as Window & { __wpeAiChatbot?: { preview?: unknown } };
  return win.__wpeAiChatbot?.preview === true;
}

export const PREVIEW_CONFIG_MESSAGE_TYPE = "WPE_CHATBOT_PREVIEW_CONFIG" as const;

export type PreviewDefaultLayout = "floating" | "side_panel" | "embedded_block";

/**
 * Snapshot of all previewable config fields plus computed branding CSS.
 * Field names match WpeAiChatbotConfig so the widget can spread the
 * override directly. Undefined fields are not overridden.
 */
export interface PreviewConfigPayload {
  fabIcon?: string;
  fabLabel?: string;
  defaultLayout?: PreviewDefaultLayout;
  suggestedPrompts?: readonly string[];
  welcomeMessage?: string;
  composerPlaceholder?: string;
  privacyBannerEnabled?: boolean;
  privacyBannerMessage?: string;
  privacyPolicyLabel?: string;
  privacyPolicyUrl?: string;
  brandingCss?: string;
}

export interface PreviewConfigMessage {
  type: typeof PREVIEW_CONFIG_MESSAGE_TYPE;
  payload: PreviewConfigPayload;
}

const PREVIEW_CONFIG_FIELDS = new Set<keyof PreviewConfigPayload>([
  "fabIcon",
  "fabLabel",
  "defaultLayout",
  "suggestedPrompts",
  "welcomeMessage",
  "composerPlaceholder",
  "privacyBannerEnabled",
  "privacyBannerMessage",
  "privacyPolicyLabel",
  "privacyPolicyUrl",
  "brandingCss",
]);

function isOptionalString(value: unknown): value is string | undefined {
  return value === undefined || typeof value === "string";
}

function isPreviewConfigPayload(data: unknown): data is PreviewConfigPayload {
  if (typeof data !== "object" || data === null || Array.isArray(data)) {
    return false;
  }

  const payload = data as Record<string, unknown>;
  if (
    !Object.keys(payload).every((key) =>
      PREVIEW_CONFIG_FIELDS.has(key as keyof PreviewConfigPayload),
    )
  ) {
    return false;
  }

  return (
    isOptionalString(payload.fabIcon) &&
    isOptionalString(payload.fabLabel) &&
    (payload.defaultLayout === undefined ||
      payload.defaultLayout === "floating" ||
      payload.defaultLayout === "side_panel" ||
      payload.defaultLayout === "embedded_block") &&
    (payload.suggestedPrompts === undefined ||
      (Array.isArray(payload.suggestedPrompts) &&
        payload.suggestedPrompts.every((prompt) => typeof prompt === "string"))) &&
    isOptionalString(payload.welcomeMessage) &&
    isOptionalString(payload.composerPlaceholder) &&
    (payload.privacyBannerEnabled === undefined ||
      typeof payload.privacyBannerEnabled === "boolean") &&
    isOptionalString(payload.privacyBannerMessage) &&
    isOptionalString(payload.privacyPolicyLabel) &&
    isOptionalString(payload.privacyPolicyUrl) &&
    isOptionalString(payload.brandingCss)
  );
}

export function isPreviewConfigMessage(data: unknown): data is PreviewConfigMessage {
  return (
    typeof data === "object" &&
    data !== null &&
    (data as PreviewConfigMessage).type === PREVIEW_CONFIG_MESSAGE_TYPE &&
    isPreviewConfigPayload((data as PreviewConfigMessage).payload)
  );
}

/**
 * Audience toggle for greeting resolution. Used by the admin bridge,
 * not sent to the widget — the admin resolves the welcome message
 * before building the snapshot.
 */
export type PreviewGreetingAudience = "logged_in" | "anonymous";

export interface PreviewGreetingPayload {
  welcome_message_logged_in: string;
  welcome_message_anonymous: string;
  composer_placeholder: string;
  audience: PreviewGreetingAudience;
}
