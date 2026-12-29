{{/*
The chart's shared names and pod pieces (steps 5.1 and 5.2). The Deployment, the
CronJob and the first-run Job run the same image with the same settings, files and
security context, from the templates below.
This program is licensed under the terms of the GNU General Public License v3.0.
*/}}

{{/* The full name: fullnameOverride, or the release name. */}}
{{- define "russetleaf-wordpress.fullname" -}}
{{- default .Release.Name .Values.fullnameOverride | trunc 63 | trimSuffix "-" -}}
{{- end -}}

{{/* The image reference: by digest, or by tag for kind only; one of them is required. */}}
{{- define "russetleaf-wordpress.image" -}}
{{- if .Values.image.digest -}}
{{- printf "%s@%s" .Values.image.repository .Values.image.digest -}}
{{- else if .Values.image.tag -}}
{{- printf "%s:%s" .Values.image.repository .Values.image.tag -}}
{{- else -}}
{{- fail "image.digest (or, for kind only, image.tag) must be set" -}}
{{- end -}}
{{- end -}}

{{/* The exporter's image: its tag, and its digest when set. */}}
{{- define "russetleaf-wordpress.exporterImage" -}}
{{- $image := .Values.exporter.image -}}
{{- if $image.digest -}}
{{- printf "%s:%s@%s" $image.repository $image.tag $image.digest -}}
{{- else -}}
{{- printf "%s:%s" $image.repository $image.tag -}}
{{- end -}}
{{- end -}}

{{/*
The labels Kyverno requires (naming standard: app.kubernetes.io/name and part-of; Kyverno
fills env in from the namespace), with part-of wordpress as on the database's and the
cache's objects (step 4.5), and the release's version on the objects themselves.
*/}}
{{- define "russetleaf-wordpress.labels" -}}
{{ include "russetleaf-wordpress.podLabels" . }}
app.kubernetes.io/version: {{ .Chart.AppVersion | quote }}
helm.sh/chart: {{ printf "%s-%s" .Chart.Name .Chart.Version | trunc 63 | trimSuffix "-" }}
{{- end -}}

{{/*
The pods' labels: the same without the version, so a pod's identity (in Cilium's
policies, Prometheus's series and Checkov's baseline) does not change with each release.
*/}}
{{- define "russetleaf-wordpress.podLabels" -}}
app.kubernetes.io/name: wordpress
app.kubernetes.io/part-of: wordpress
app.kubernetes.io/instance: {{ .Release.Name }}
{{- end -}}

{{/* The labels that select the pods of one component (web, cron or install). */}}
{{- define "russetleaf-wordpress.selectorLabels" -}}
app.kubernetes.io/name: wordpress
app.kubernetes.io/instance: {{ .Release.Name }}
{{- end -}}

{{/* The site's hostname, from site.url. */}}
{{- define "russetleaf-wordpress.host" -}}
{{- (urlParse (required "site.url must be set" .Values.site.url)).host -}}
{{- end -}}

{{/* The pod's security context: the image's user, the restricted profile. */}}
{{- define "russetleaf-wordpress.podSecurityContext" -}}
runAsNonRoot: true
runAsUser: 10033
runAsGroup: 10033
fsGroup: 10033
seccompProfile:
  type: RuntimeDefault
{{- end -}}

{{/* Every container's security context. */}}
{{- define "russetleaf-wordpress.containerSecurityContext" -}}
allowPrivilegeEscalation: false
readOnlyRootFilesystem: true
runAsNonRoot: true
capabilities:
  drop:
    - ALL
{{- end -}}

{{/*
The WordPress container's environment: settings as variables, secrets as files (each
*_FILE names a mounted file; config/wp-config.php reads them).
*/}}
{{- define "russetleaf-wordpress.env" -}}
- name: WP_HOME
  value: {{ required "site.url must be set" .Values.site.url | quote }}
- name: WP_SITEURL
  value: {{ .Values.site.url | quote }}
- name: WP_ENVIRONMENT_TYPE
  value: {{ .Values.site.environmentType | quote }}
- name: DISABLE_WP_CRON
  value: {{ .Values.cron.enabled | quote }}
- name: APACHE_MAX_REQUEST_WORKERS
  value: {{ .Values.apache.maxRequestWorkers | quote }}
- name: WORDPRESS_DB_HOST
  value: {{ .Values.database.host | quote }}
- name: WORDPRESS_DB_NAME
  value: {{ .Values.database.name | quote }}
- name: WORDPRESS_DB_AUTH
  value: {{ .Values.database.auth | quote }}
- name: WORDPRESS_DB_USER_FILE
  value: /run/secrets/wordpress-db/username
- name: WORDPRESS_DB_PASSWORD_FILE
  value: /run/secrets/wordpress-db/password
- name: WORDPRESS_DB_SSL_CA
  value: /etc/russetleaf/internal-ca/ca.crt
- name: WORDPRESS_SALTS_DIR
  value: /run/secrets/wordpress-salts
- name: WORDPRESS_REDIS_HOST
  value: {{ .Values.cache.host | quote }}
- name: WORDPRESS_REDIS_PORT
  value: {{ .Values.cache.port | quote }}
- name: WORDPRESS_REDIS_USER
  value: {{ .Values.cache.user | quote }}
- name: WORDPRESS_REDIS_PASSWORD_FILE
  value: /run/secrets/wordpress-cache/password
# Keeps one release's cache keys apart from another's on a shared Valkey (staging).
- name: WORDPRESS_CACHE_KEY_SALT
  value: {{ printf "%s:" .Release.Namespace | quote }}
{{- if .Values.media.enabled }}
- name: S3_UPLOADS_BUCKET
  value: {{ required "media.bucket must be set" .Values.media.bucket | quote }}
- name: S3_UPLOADS_REGION
  value: {{ .Values.media.region | quote }}
- name: S3_UPLOADS_BUCKET_URL
  value: {{ required "media.bucketUrl must be set" .Values.media.bucketUrl | quote }}
- name: S3_UPLOADS_KEY_FILE
  value: /run/secrets/wordpress-media/access_key_id
- name: S3_UPLOADS_SECRET_FILE
  value: /run/secrets/wordpress-media/secret_access_key
{{- if .Values.media.endpoint }}
- name: S3_UPLOADS_ENDPOINT
  value: {{ .Values.media.endpoint | quote }}
{{- end }}
{{- end }}
{{- if .Values.mail.enabled }}
- name: WORDPRESS_SMTP_HOST
  value: {{ .Values.mail.host | quote }}
- name: WORDPRESS_SMTP_PORT
  value: {{ .Values.mail.port | quote }}
- name: WORDPRESS_SMTP_USER_FILE
  value: /run/secrets/wordpress-smtp/username
- name: WORDPRESS_SMTP_PASSWORD_FILE
  value: /run/secrets/wordpress-smtp/password
{{- with .Values.mail.from }}
- name: WORDPRESS_MAIL_FROM
  value: {{ . | quote }}
{{- end }}
{{- with .Values.mail.fromName }}
- name: WORDPRESS_MAIL_FROM_NAME
  value: {{ . | quote }}
{{- end }}
{{- end }}
{{- if .Values.oidc.enabled }}
{{- $oidc := .Values.oidc }}
{{- if not $oidc.allowedEmails }}
{{- fail "oidc.allowedEmails must list at least one address when oidc.enabled is true (an empty list refuses everyone)" }}
{{- end }}
- name: WORDPRESS_OIDC_ISSUER
  value: {{ required "oidc.issuer must be set" $oidc.issuer | quote }}
- name: WORDPRESS_OIDC_ENDPOINT_LOGIN_URL
  value: {{ $oidc.endpoints.login | quote }}
- name: WORDPRESS_OIDC_ENDPOINT_TOKEN_URL
  value: {{ $oidc.endpoints.token | quote }}
- name: WORDPRESS_OIDC_ENDPOINT_USERINFO_URL
  value: {{ $oidc.endpoints.userinfo | quote }}
- name: WORDPRESS_OIDC_ENDPOINT_JWKS_URL
  value: {{ $oidc.endpoints.jwks | quote }}
- name: WORDPRESS_OIDC_CLIENT_ID_FILE
  value: /run/secrets/wordpress-oidc/client_id
- name: WORDPRESS_OIDC_CLIENT_SECRET_FILE
  value: /run/secrets/wordpress-oidc/client_secret
- name: RL_OIDC_ALLOWED_EMAILS
  value: {{ $oidc.allowedEmails | join "," | quote }}
- name: RL_OIDC_HOSTED_DOMAIN
  value: {{ $oidc.hostedDomain | quote }}
{{- end }}
- name: RUSSETLEAF_FORCE_HTTPS
  value: {{ .Values.site.forceHttps | toString | quote }}
- name: RUSSETLEAF_PRIVACY_EXPORTS
  value: {{ required "privacyExports.location must be set, to bucket-root or uploads: step 5.2's decision 8 (where personal-data exports are kept) is pending, so the chart has no default" .Values.privacyExports.location | quote }}
{{- end -}}

{{/* The WordPress container's mounts: the secrets as files, the CA, the writable paths. */}}
{{- define "russetleaf-wordpress.volumeMounts" -}}
- name: wordpress-db
  mountPath: /run/secrets/wordpress-db
  readOnly: true
- name: wordpress-cache
  mountPath: /run/secrets/wordpress-cache
  readOnly: true
- name: wordpress-salts
  mountPath: /run/secrets/wordpress-salts
  readOnly: true
{{- if .Values.media.enabled }}
- name: wordpress-media
  mountPath: /run/secrets/wordpress-media
  readOnly: true
{{- end }}
{{- if .Values.mail.enabled }}
- name: wordpress-smtp
  mountPath: /run/secrets/wordpress-smtp
  readOnly: true
{{- end }}
{{- if .Values.oidc.enabled }}
- name: wordpress-oidc
  mountPath: /run/secrets/wordpress-oidc
  readOnly: true
{{- end }}
- name: internal-ca
  mountPath: /etc/russetleaf/internal-ca
  readOnly: true
- name: tmp
  mountPath: /tmp
- name: apache-run
  mountPath: /run/apache2
- name: apache-lock
  mountPath: /var/lock/apache2
- name: php-sessions
  mountPath: /var/lib/php/sessions
{{- end -}}

{{/* The pod's volumes: Secrets as files (only the keys WordPress reads), emptyDirs. */}}
{{- define "russetleaf-wordpress.volumes" -}}
- name: wordpress-db
  secret:
    secretName: {{ .Values.database.secretName }}
    defaultMode: 0440
    items:
      - key: username
        path: username
      - key: password
        path: password
- name: wordpress-cache
  secret:
    secretName: {{ .Values.cache.secretName }}
    defaultMode: 0440
    items:
      - key: {{ .Values.cache.secretKey }}
        path: password
- name: wordpress-salts
  secret:
    secretName: {{ .Values.salts.secretName }}
    defaultMode: 0440
{{- if .Values.media.enabled }}
- name: wordpress-media
  secret:
    secretName: {{ .Values.media.secretName }}
    defaultMode: 0440
    items:
      - key: access_key_id
        path: access_key_id
      - key: secret_access_key
        path: secret_access_key
{{- end }}
{{- if .Values.mail.enabled }}
- name: wordpress-smtp
  secret:
    secretName: {{ .Values.mail.secretName }}
    defaultMode: 0440
    items:
      - key: username
        path: username
      - key: password
        path: password
{{- end }}
{{- if .Values.oidc.enabled }}
- name: wordpress-oidc
  secret:
    secretName: {{ .Values.oidc.secretName }}
    defaultMode: 0440
    items:
      - key: client_id
        path: client_id
      - key: client_secret
        path: client_secret
{{- end }}
- name: internal-ca
  configMap:
    name: {{ .Values.database.caConfigMap }}
    items:
      - key: ca.crt
        path: ca.crt
- name: tmp
  emptyDir:
    sizeLimit: 256Mi
- name: apache-run
  emptyDir:
    medium: Memory
    sizeLimit: 8Mi
- name: apache-lock
  emptyDir:
    medium: Memory
    sizeLimit: 8Mi
- name: php-sessions
  emptyDir:
    sizeLimit: 64Mi
{{- end -}}

{{/* The pod-level settings every WordPress pod shares. */}}
{{- define "russetleaf-wordpress.podCommon" -}}
automountServiceAccountToken: false
serviceAccountName: {{ include "russetleaf-wordpress.fullname" . }}
{{- if not (kindIs "invalid" .Values.hostUsers) }}
hostUsers: {{ .Values.hostUsers }}
{{- end }}
securityContext:
  {{- include "russetleaf-wordpress.podSecurityContext" . | nindent 2 }}
{{- end -}}
