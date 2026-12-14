package com.planify.app.data.repository

import com.planify.app.data.model.CheckIn
import com.planify.app.data.model.InstanceProfile
import com.planify.app.data.model.ScanResult
import com.planify.app.data.model.ScanStatus
import com.planify.app.data.network.ApiError
import com.planify.app.data.network.HttpClient
import com.planify.app.data.network.HttpMethod
import java.io.IOException
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.put

class CheckInRepository(private val httpClient: HttpClient) {
    suspend fun performCheckIn(checkIn: CheckIn, instance: InstanceProfile): ScanResult {
        val body = buildJsonObject {
            put("ticket_id", checkIn.ticketId)
            checkIn.ticketCode?.let { put("ticket_code", it) }
            put("event_id", checkIn.eventId)
            checkIn.attendeeName?.let { put("attendee_name", it) }
            checkIn.gateId?.let { put("gate_id", it) }
            checkIn.deviceId?.let { put("device_id", it) }
            put("action", checkIn.action.name)
            put("ts", checkIn.timestamp.toString())
            put("idempotency_key", checkIn.idempotencyKey())
        }

        val response = httpClient.request<JsonObject>(
            path = "/api/checkins",
            method = HttpMethod.POST,
            query = null,
            body = body.toString(),
            instance = instance,
            additionalHeaders = null
        )
        return CheckInParser.parseScanResult(response)
    }

    suspend fun fetchCheckIns(eventId: String, instance: InstanceProfile): List<CheckIn> {
        val response = httpClient.request<JsonObject>(
            path = "/api/checkins",
            method = HttpMethod.GET,
            query = mapOf("event_id" to eventId),
            body = null,
            instance = instance,
            additionalHeaders = null
        )
        val data = response["data"] as? JsonArray
        return data?.mapNotNull { (it as? JsonObject)?.let(CheckInParser::parseCheckIn) } ?: emptyList()
    }

    suspend fun scanTicket(
        code: String,
        eventId: String,
        gateId: String?,
        deviceId: String?,
        instance: InstanceProfile
    ): ScanResult {
        val body = ticketScanRequest(code, eventId)
        return try {
            val (rawData, _) = httpClient.requestRaw(
                path = "/api/tickets/scan",
                method = HttpMethod.POST,
                query = null,
                body = body.toString(),
                instance = instance,
                additionalHeaders = null
            )

            ticketScanSuccess(rawData.decodeToString(), gateId)
        } catch (e: ApiError) {
            return when (e) {
                is ApiError.ServerError -> ticketScanFailure(e.statusCode, e.body)
                ApiError.Unauthorized -> ScanResult(status = ScanStatus.invalid, message = "Unauthorized")
                ApiError.Forbidden -> ScanResult(status = ScanStatus.invalid, message = "Not authorized to scan this ticket")
                else -> ScanResult(status = ScanStatus.unknown, message = e.message)
            }
        } catch (e: IOException) {
            ScanResult(status = ScanStatus.unknown, message = "Unable to confirm scan. Check admission before retrying.")
        }
    }
}

internal fun ticketScanRequest(code: String, eventId: String): JsonObject = buildJsonObject {
    put("code", parseTicketCode(code))
    eventId.trim().takeIf { it.isNotEmpty() }?.let { put("event_id", it) }
}

internal fun ticketScanSuccess(body: String, gateId: String?): ScanResult {
    val data = try {
        (Json.parseToJsonElement(body) as? JsonObject)?.get("data") as? JsonObject
    } catch (e: SerializationException) {
        null
    }
    val sale = data?.get("sale") as? JsonObject
    val entryId = (data?.get("entry_id") as? JsonPrimitive)?.intOrNull
    val saleId = (data?.get("sale_id") as? JsonPrimitive)?.intOrNull
    val scannedAt = (data?.get("scanned_at") as? JsonPrimitive)?.contentOrNull
    if (data == null || sale == null || entryId == null || entryId <= 0 ||
        saleId == null || saleId <= 0 || scannedAt.isNullOrBlank()) {
        return ScanResult(status = ScanStatus.unknown, message = "Unable to confirm scan. Check admission before retrying.")
    }
    return CheckInParser.parseScanResult(buildScanResultFromScanData(data, gateId))
}

internal fun ticketScanFailure(status: Int, body: String?): ScanResult {
    val response = try {
        body?.let { Json.parseToJsonElement(it) as? JsonObject }
    } catch (e: SerializationException) {
        null
    }
    val code = (response?.get("code") as? JsonPrimitive)?.contentOrNull
    val error = (response?.get("error") as? JsonPrimitive)?.contentOrNull
    return when {
        status == 409 && code == "already_used" ->
            ScanResult(status = ScanStatus.already_used, message = "This ticket has already been used")
        status == 409 && code == "wrong_event" ->
            ScanResult(status = ScanStatus.wrong_event, message = "This ticket is for a different event")
        status == 422 && code == "individual_ticket_required" ->
            ScanResult(status = ScanStatus.invalid, message = "Scan an individual ticket QR code")
        status == 404 -> ScanResult(status = ScanStatus.invalid, message = "Ticket not found")
        status == 400 -> {
            val text = error?.lowercase().orEmpty()
            when {
                text.contains("not valid for today") -> ScanResult(status = ScanStatus.wrong_date, message = "Not valid for today")
                text.contains("not paid") -> ScanResult(status = ScanStatus.unpaid, message = "Ticket not paid")
                text.contains("cancelled") -> ScanResult(status = ScanStatus.cancelled, message = "Ticket cancelled")
                text.contains("refunded") -> ScanResult(status = ScanStatus.refunded, message = "Ticket refunded")
                else -> ScanResult(status = ScanStatus.invalid, message = error ?: "Ticket scan failed")
            }
        }
        else -> ScanResult(status = ScanStatus.unknown, message = "Ticket scan failed (HTTP $status)")
    }
}

private fun buildScanResultFromScanData(scanData: JsonObject, gateId: String?): JsonObject {
    val sale = scanData["sale"] as? JsonObject
    val holder = (sale?.get("name") as? JsonPrimitive)?.contentOrNull
    val event = sale?.get("event") as? JsonObject
    val eventName = (event?.get("name") as? JsonPrimitive)?.contentOrNull
    val eventId = (sale?.get("event_id") as? JsonPrimitive)?.intOrNull?.toString()
    val ticketId = (scanData["sale_id"] as? JsonPrimitive)?.intOrNull?.toString()
    val checkedAt = (scanData["scanned_at"] as? JsonPrimitive)?.contentOrNull

    return buildJsonObject {
        put("status", "admitted")
        ticketId?.let { put("ticket_id", it) }
        holder?.let { put("holder", it) }
        eventId?.let { put("event_id", it) }
        eventName?.let { put("event_name", it) }
        checkedAt?.let { put("checked_in_at", it) }
        gateId?.let { put("gate_id", it) }
    }
}

private fun parseTicketCode(code: String): String {
    val trimmed = code.trim()
    return if (trimmed.startsWith("http://") || trimmed.startsWith("https://")) {
        try {
            val uri = java.net.URI(trimmed)
            val parts = uri.rawPath.orEmpty().split("/").filter { it.isNotBlank() }
            if (parts.size >= 4 && parts[0] == "ticket" && parts[1] == "view") {
                java.net.URLDecoder.decode(parts[3].replace("+", "%2B"), "UTF-8")
            } else {
                trimmed
            }
        } catch (e: java.net.URISyntaxException) {
            trimmed
        } catch (e: IllegalArgumentException) {
            trimmed
        }
    } else {
        trimmed
    }
}
