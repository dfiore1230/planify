package com.planify.app.util

fun buildAbsoluteUrl(apiBaseUrl: String, path: String): String {
    if (path.startsWith("http://") || path.startsWith("https://")) return path

    val trimmed = apiBaseUrl.removeSuffix("/")
    val webBase = if (trimmed.endsWith("/api")) trimmed.removeSuffix("/api") else trimmed
    val normalizedPath = if (path.startsWith("/")) path else "/$path"
    return webBase + normalizedPath
}
