package com.planify.app.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ColorScheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.graphics.Color

val LocalThemeColors = staticCompositionLocalOf { ThemeColors.default() }

@Composable
fun PlanifyTheme(themeState: ThemeState, content: @Composable () -> Unit) {
    val colors = themeState.theme
    val mode by themeState.themeMode.collectAsState()
    val preset by themeState.appearancePreset.collectAsState()
    val darkBySystem = isSystemInDarkTheme()
    val useDark = mode == "dark" || (mode == "system" && darkBySystem)
    val scheme = brandedColorScheme(colors, useDark, preset)

    CompositionLocalProvider(LocalThemeColors provides colors) {
        MaterialTheme(
            colorScheme = scheme,
            content = content
        )
    }
}

internal fun brandedColorScheme(colors: ThemeColors, useDark: Boolean, preset: String = "standard"): ColorScheme {
    val onPrimary = contrastingForeground(colors.primary)
    val onSecondary = contrastingForeground(colors.secondary)
    val onTertiary = contrastingForeground(colors.accent)
    val dark = if (preset == "standard") useDark else preset == "midnight"
    val baseScheme = if (dark) darkColorScheme() else lightColorScheme()
    val page = when (preset) {
        "canvas" -> Color(0xFFEFEDE8)
        "midnight" -> Color(0xFF141A1A)
        "studio" -> Color(0xFFEDF0F3)
        else -> if (dark) baseScheme.background else colors.background
    }
    val surface = when (preset) {
        "canvas" -> Color(0xFFFAF9F5)
        "midnight" -> Color(0xFF1C2423)
        "studio" -> Color.White
        else -> if (dark) baseScheme.surface else colors.background
    }
    val ink = when (preset) {
        "canvas" -> Color(0xFF20231F)
        "midnight" -> Color(0xFFF0F3EA)
        "studio" -> Color(0xFF17212B)
        else -> if (dark) baseScheme.onBackground else colors.text
    }
    return baseScheme.copy(
        primary = colors.primary,
        secondary = colors.secondary,
        tertiary = colors.accent,
        background = page,
        surface = surface,
        surfaceContainerLow = if (preset == "standard") baseScheme.surfaceContainerLow else surface,
        onPrimary = onPrimary,
        onSecondary = onSecondary,
        onTertiary = onTertiary,
        onBackground = ink,
        onSurface = ink
    )
}
