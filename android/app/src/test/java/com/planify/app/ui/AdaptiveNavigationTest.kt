package com.planify.app.ui

import androidx.compose.ui.unit.dp
import org.junit.Assert.assertFalse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class AdaptiveNavigationTest {
    @Test
    fun navigationRailStartsAtTabletWidthBreakpoint() {
        assertFalse(shouldUseNavigationRail(599.dp))
        assertTrue(shouldUseNavigationRail(600.dp))
    }

    @Test
    fun tabletContentWidthIsCappedAtTwelveHundredDp() {
        assertEquals(1200.dp, tabletContentMaxWidth)
    }
}
