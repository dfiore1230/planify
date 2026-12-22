package com.planify.app.data.model

import kotlinx.datetime.Instant
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class NextEventTest {
    private val now = Instant.fromEpochSeconds(1_000)

    private fun event(
        id: String,
        start: Long,
        end: Long,
        state: PublishState = PublishState.published
    ) = Event(
        id = id,
        name = id,
        startAt = Instant.fromEpochSeconds(start),
        endAt = Instant.fromEpochSeconds(end),
        publishState = state
    )

    @Test
    fun prefersEarliestOngoingThenUpcomingEvent() {
        val events = listOf(
            event("later", 1_500, 1_600),
            event("ongoing", 900, 1_100),
            event("next", 1_200, 1_300),
            event("past", 100, 1_000)
        )
        assertEquals("ongoing", nextEvent(events, now)?.id)
        assertEquals("next", nextEvent(events, Instant.fromEpochSeconds(1_100))?.id)
    }

    @Test
    fun excludesArchivedAndEndedEventsAndBreaksTiesById() {
        val events = listOf(
            event("archived", 1_001, 1_200, PublishState.archived),
            event("ended", 100, 1_000),
            event("b", 1_100, 1_200),
            event("a", 1_100, 1_200)
        )
        assertEquals("a", nextEvent(events, now)?.id)
        assertNull(nextEvent(events.take(2), now))
        assertNull(nextEvent(emptyList(), now))
    }
}
