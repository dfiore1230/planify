package com.planify.app.data.repository

import com.planify.app.data.model.InstanceProfile
import com.planify.app.data.model.ReportingData
import com.planify.app.data.model.ReportingEnvelope
import com.planify.app.data.model.ReportingOrderEnvelope
import com.planify.app.data.model.ReportingOrderPage
import com.planify.app.data.network.HttpClient
import com.planify.app.data.network.HttpMethod

class ReportingRepository(private val httpClient: HttpClient) {
    suspend fun fetchOrders(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        page: Int,
        instance: InstanceProfile
    ): ReportingOrderPage {
        val query = mutableMapOf<String, String?>(
            "from" to from,
            "to" to to,
            "period" to period,
            "ticket_type" to ticketType.ifEmpty { null },
            "status" to status,
            "page" to page.toString()
        )
        if (eventId != null) query["event_id"] = eventId.toString()

        return httpClient.request<ReportingOrderEnvelope>(
            path = "/api/reports/orders",
            method = HttpMethod.GET,
            query = query,
            body = null,
            instance = instance,
            additionalHeaders = null
        ).data
    }

    suspend fun fetch(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        attendanceSource: String,
        instance: InstanceProfile
    ): ReportingData {
        val query = mutableMapOf<String, String?>(
            "from" to from,
            "to" to to,
            "period" to period,
            "ticket_type" to ticketType.ifEmpty { null },
            "status" to status,
            "attendance_source" to attendanceSource
        )
        if (eventId != null) query["event_id"] = eventId.toString()

        return httpClient.request<ReportingEnvelope>(
            path = "/api/reports",
            method = HttpMethod.GET,
            query = query,
            body = null,
            instance = instance,
            additionalHeaders = null
        ).data
    }

    suspend fun exportCsv(
        eventId: Int?,
        from: String,
        to: String,
        period: String,
        ticketType: String,
        status: String,
        attendanceSource: String,
        instance: InstanceProfile
    ): ByteArray {
        val query = mutableMapOf<String, String?>(
            "from" to from,
            "to" to to,
            "period" to period,
            "ticket_type" to ticketType.ifEmpty { null },
            "status" to status,
            "attendance_source" to attendanceSource
        )
        if (eventId != null) query["event_id"] = eventId.toString()

        val (data, response) = httpClient.requestRaw(
            path = "/api/reports/export/csv",
            method = HttpMethod.GET,
            query = query,
            instance = instance
        )
        check(response.header("Content-Type").orEmpty().lowercase().contains("text/csv")) {
            "The server did not return a CSV report."
        }
        return data
    }
}
