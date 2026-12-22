package com.planify.app.ui.theme

import androidx.compose.ui.graphics.Color
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class ThemeContrastTest {
    @Test
    fun contrastingForegroundChoosesWhiteForDarkPrimary() {
        assertEquals(Color.White, contrastingForeground(Color(0xFF1F2937)))
    }

    @Test
    fun contrastingForegroundChoosesBlackForLightPrimary() {
        assertEquals(Color.Black, contrastingForeground(Color(0xFFFFFFFF)))
    }

    @Test
    fun contrastingForegroundChoosesBlackForYellowAccent() {
        assertEquals(Color.Black, contrastingForeground(Color(0xFFFFF200)))
    }

    @Test
    fun darkModeKeepsReadableDarkSurfacesWithLightOrganizationBranding() {
        val colors = ThemeColors.default().copy(background = Color.White, text = Color.Black)
        val scheme = brandedColorScheme(colors, useDark = true)

        assertTrue(contrastRatio(scheme.onSurface, scheme.surface) >= 4.5)
        assertTrue(contrastRatio(scheme.onBackground, scheme.background) >= 4.5)
        assertTrue(scheme.background != colors.background)
        assertEquals(colors.primary, scheme.primary)
    }

    @Test
    fun lightModeRetainsOrganizationSurfaceColors() {
        val colors = ThemeColors.default()
        val scheme = brandedColorScheme(colors, useDark = false)

        assertEquals(colors.background, scheme.background)
        assertEquals(colors.text, scheme.onBackground)
    }

    @Test
    fun presetsKeepBrandingAndReadableSurfacesInEitherDeviceMode() {
        val colors = ThemeColors.default().copy(primary = Color(0xFFFFF200))
        for (preset in listOf("canvas", "midnight", "studio")) {
            for (dark in listOf(false, true)) {
                val scheme = brandedColorScheme(colors, dark, preset)
                assertEquals(colors.primary, scheme.primary)
                assertTrue(contrastRatio(scheme.onPrimary, scheme.primary) >= 4.5)
                assertTrue(contrastRatio(scheme.onSurface, scheme.surface) >= 4.5)
                assertTrue(contrastRatio(scheme.onSurface, scheme.surfaceContainerLow) >= 4.5)
                assertTrue(contrastRatio(scheme.onSurfaceVariant, scheme.surfaceContainerLow) >= 4.5)
                assertTrue(contrastRatio(scheme.onBackground, scheme.background) >= 4.5)
            }
        }
    }
}
