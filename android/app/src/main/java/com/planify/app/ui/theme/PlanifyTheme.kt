package com.planify.app.ui.theme

import androidx.compose.material3.MaterialTheme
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
    val darkBySystem = isSystemInDarkTheme()
    val useDark = mode == "dark" || (mode == "system" && darkBySystem)
    val onPrimary = contrastingForeground(colors.primary)
    val onSecondary = contrastingForeground(colors.secondary)
    val onTertiary = contrastingForeground(colors.accent)
    val baseScheme = if (useDark) darkColorScheme() else lightColorScheme()
    val scheme = baseScheme.copy(
        primary = colors.primary,
        secondary = colors.secondary,
        tertiary = colors.accent,
        background = colors.background,
        surface = colors.background,
        onPrimary = onPrimary,
        onSecondary = onSecondary,
        onTertiary = onTertiary,
        onBackground = colors.text,
        onSurface = colors.text
    )

    CompositionLocalProvider(LocalThemeColors provides colors) {
        MaterialTheme(
            colorScheme = scheme,
            content = content
        )
    }
}
