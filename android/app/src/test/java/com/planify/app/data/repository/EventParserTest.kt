package com.planify.app.data.repository

import kotlinx.datetime.Instant
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import com.planify.app.data.model.PublishState
import com.planify.app.data.model.nextEvent
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class EventParserTest {
    @Test
    fun readsArchivedStateFromSnakeCaseApiResponse() {
        val json = Json.parseToJsonElement(
            """{"id":"1","name":"Event","publish_state":"archived"}"""
        ).jsonObject
        assertEquals(PublishState.archived, EventParser.parseEvent(json).publishState)
    }

    @Test
    fun missingStartTimeDoesNotCreateAnUpcomingEvent() {
        val json = Json.parseToJsonElement("""{"id":"1","name":"Event"}""").jsonObject
        val event = EventParser.parseEvent(json)
        assertFalse(event.hasScheduledStart)
        assertNull(nextEvent(listOf(event), event.startAt))
    }

    @Test
    fun usesPerEventPermissionsAndDefaultsMissingPermissionsToDenied() {
        val scanner = Json.parseToJsonElement(
            """{"id":"1","name":"Event","permissions":{"can_edit":false,"can_clone":false,"can_scan":true}}"""
        ).jsonObject
        val event = EventParser.parseEvent(scanner)
        assertTrue(event.canScan)
        assertFalse(event.canEdit)
        assertFalse(event.canClone)
        val olderServer = EventParser.parseEvent(Json.parseToJsonElement("""{"id":"2"}""").jsonObject)
        assertFalse(olderServer.canScan)
        assertFalse(olderServer.canEdit)
        assertFalse(olderServer.canClone)
    }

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
