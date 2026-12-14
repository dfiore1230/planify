package com.planify.app.data.repository

import kotlinx.datetime.Instant
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Test

class EventParserTest {
    @Test
    fun computesEndTimeFromDurationOrDefault() {
        val start = Instant.parse("2026-12-10T12:00:00Z")
        val twoHours = Json.parseToJsonElement(
            """{"id":"1","name":"Event","starts_at":"2026-12-10T12:00:00Z","duration":2}"""
        ).jsonObject
        val withoutDuration = Json.parseToJsonElement(
            """{"id":"1","name":"Event","starts_at":"2026-12-10T12:00:00Z"}"""
        ).jsonObject

        assertEquals(start.epochSeconds + 7200, EventParser.parseEvent(twoHours).endAt.epochSeconds)
        assertEquals(start.epochSeconds + 3600, EventParser.parseEvent(withoutDuration).endAt.epochSeconds)
    }
}
