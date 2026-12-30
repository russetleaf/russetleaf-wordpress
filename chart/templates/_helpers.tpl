{{/*
The chart's shared names (step 5.1's skeleton; step 5.2's templates use them).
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

{{/* The labels Kyverno requires (naming standard). */}}
{{- define "russetleaf-wordpress.labels" -}}
app.kubernetes.io/name: wordpress
app.kubernetes.io/part-of: russetleaf
app.kubernetes.io/instance: {{ .Release.Name }}
app.kubernetes.io/version: {{ .Chart.AppVersion | quote }}
helm.sh/chart: {{ printf "%s-%s" .Chart.Name .Chart.Version | trunc 63 | trimSuffix "-" }}
{{- end -}}
