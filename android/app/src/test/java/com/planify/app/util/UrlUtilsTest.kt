package com.planify.app.util

import org.junit.Assert.assertEquals
import org.junit.Test

class UrlUtilsTest {
    @Test
    fun keepsAbsoluteImageUrls() {
        assertEquals(
            "https://cdn.example.com/flyer.jpg",
            buildAbsoluteUrl("https://events.example.com/api", "https://cdn.example.com/flyer.jpg")
        )
    }

    @Test
    fun resolvesRelativeImagePathsAgainstTheWebBase() {
        assertEquals(
            "https://events.example.com/storage/flyer.jpg",
            buildAbsoluteUrl("https://events.example.com/api/", "/storage/flyer.jpg")
        )
        assertEquals(
            "https://events.example.com/storage/flyer.jpg",
            buildAbsoluteUrl("https://events.example.com/api", "storage/flyer.jpg")
        )
    }
}
