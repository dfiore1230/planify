package com.planify.app.data.repository

import com.planify.app.data.model.ScanStatus
import com.planify.app.data.network.sanitizedRequestPath
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class TicketScanTest {
    @Test
    fun requestLoggingRedactsTicketPaths() {
        assertEquals("/api/tickets/<redacted>", sanitizedRequestPath("/api/tickets/ticket-secret"))
        assertEquals("/api/tickets/scan", sanitizedRequestPath("/api/tickets/scan"))
    }

    @Test
    fun rejectsMalformedSuccessWithoutAdmitting() {
        assertEquals(ScanStatus.unknown, ticketScanSuccess("not json", null).status)
        assertEquals(ScanStatus.unknown, ticketScanSuccess("""{"data":{}}""", null).status)
        assertEquals(
            ScanStatus.unknown,
            ticketScanSuccess("""{"data":{"entry_id":2,"scanned_at":"2026-12-10T12:00:00Z","sale":{}}}""", null).status
        )
    }
    @Test
    fun sendsIndividualCodeAndSelectedEvent() {
        val expected = Json.parseToJsonElement("""{"code":"ticket-123","event_id":"encoded-event"}""")
        assertEquals(expected, ticketScanRequest(" ticket-123 ", " encoded-event "))
        assertEquals(expected, ticketScanRequest("https://example.test/ticket/view/event/ticket-123", "encoded-event"))
        assertEquals(
            Json.parseToJsonElement("""{"code":"ticket-123"}"""),
            ticketScanRequest("ticket-123", " ")
        )
    }

    @Test
    fun mapsAdmissionErrorsWithoutReportingSuccess() {
        val cases = listOf(
            Triple(409, """{"code":"already_used"}""", ScanStatus.already_used),
            Triple(409, """{"code":"wrong_event"}""", ScanStatus.wrong_event),
            Triple(422, """{"code":"individual_ticket_required"}""", ScanStatus.invalid),
            Triple(409, "not json", ScanStatus.unknown),
            Triple(400, """{"error":"This ticket is not paid"}""", ScanStatus.unpaid)
        )
        cases.forEach { (httpStatus, body, expected) ->
            val result = ticketScanFailure(httpStatus, body)
            assertEquals(expected, result.status)
            assertFalse(result.isSuccess)
        }
    }

    @Test
    fun admitsOnlyRecognizableScanResponses() {
        val success = ticketScanSuccess(
            """{"data":{"sale_id":1,"entry_id":2,"scanned_at":"2026-12-10T12:00:00Z","sale":{"name":"Guest","event_id":3}}}""",
            "gate"
        )
        assertTrue(success.isSuccess)
        assertEquals("Guest", success.holder)
        assertEquals("gate", success.gateId)
        assertEquals(ScanStatus.unknown, ticketScanSuccess("""{"data":{}}""", null).status)
        assertEquals(ScanStatus.unknown, ticketScanSuccess("not json", null).status)
    }
}
