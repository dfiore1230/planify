package com.planify.app.ui.theme

import androidx.compose.ui.graphics.Color
import org.junit.Assert.assertEquals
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
}
