export interface BootData {
  app_name: string;
  user: { name: string; email: string; lang: string; is_admin: boolean };
  root_key: string | null;
  max_file_bytes: number;
  default_domain: string;
  domains: { id: string; host: string; misconfigured: boolean }[];
  languages: Record<string, string>;
  api_docs_url: string;
  locale: string;
  messages: Record<string, string>;
}

export interface UploadFolder {
  id: string;
  parent_id: string | null;
  name: string;
  disable_thumbnails: boolean;
  disable_conversion: boolean;
  protect_uploads: boolean;
  domain_id: string | null;
  upload_count: number;
  upload_bytes: number;
  upload_key: string | null;
  upload_url: string | null;
  share_url: string | null;
  share_expires_at: string | null;
  share_expired: boolean;
  share_lang: string;
}

export interface UploadItem {
  id: string;
  name: string;
  width: number | null;
  height: number | null;
  size: number;
  readable_size: string;
  readable_original_size: string;
  readable_additional_size: string;
  uploaded_at: string | null;
  is_video: boolean;
  domain_id: string | null;
  domain_locked: boolean;
  is_protected: boolean;
  url: string;
  preview_url: string | null;
}

export interface UploadListing {
  uploads: UploadItem[];
  total: number;
  page: number;
  last_page: number;
  orderby: string;
  used_space: string;
  quota: string;
}

export interface AccountData {
  name: string;
  email: string;
  lang: string;
  is_admin: boolean;
  default_domain_id: string | null;
  two_factor_enabled: boolean;
  two_factor_pending: { secret: string; qr_code_svg: string } | null;
  passkeys: PasskeyItem[];
}

export interface PasskeyItem {
  id: number;
  name: string;
  authenticator: string | null;
  created_at: string | null;
  last_used_at: string | null;
}

export interface DomainCheck {
  name: string;
  ok: boolean;
  detail: string;
}

export interface DomainItem {
  id: string;
  host: string;
  aliases: string[];
  verified: boolean;
  verified_at: string | null;
  last_checked_at: string | null;
  checks: DomainCheck[];
  in_use: boolean;
  misconfigured: boolean;
  misconfigured_at: string | null;
  failed_checks: number;
  cloudflare_configured: boolean;
  cloudflare_zone_id: string | null;
  cloudflare_last_purged_at: string | null;
  cloudflare_last_error: string | null;
}
