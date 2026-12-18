package com.planify.app.data.model

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

@Serializable
data class ReportingEnvelope(
    val data: ReportingData
)

@Serializable
data class ReportingData(
    val filters: ReportingFilters,
    val currencies: Map<String, CurrencyReport>,
    val events: List<ReportingEvent> = emptyList(),
    val options: ReportingOptions
)

@Serializable
data class ReportingFilters(
    val from: String,
    val to: String,
    val timezone: String,
    val period: String,
    @SerialName("ticket_type") val ticketType: String? = null,
    val status: String,
    @SerialName("attendance_source") val attendanceSource: String
)

@Serializable
data class ReportingOptions(
    @SerialName("ticket_types") val ticketTypes: List<String>,
    val statuses: List<String>,
    @SerialName("attendance_sources") val attendanceSources: List<String>,
    val periods: List<String>
)

@Serializable
data class ReportingEvent(
    val id: Int,
    val name: String,
    val currency: String
)

@Serializable
data class CurrencyReport(
    val metrics: ReportMetrics,
    val capacity: ReportCapacity,
    val daily: List<DailyReportPoint>,
    @SerialName("ticket_types") val ticketTypes: List<TicketTypeReport>
)

@Serializable
data class ReportMetrics(
    @SerialName("gross_paid") val grossPaid: Double,
    @SerialName("paid_orders") val paidOrders: Int,
    @SerialName("actual_refunds_for_order_cohort") val actualRefundsForOrderCohort: Double,
    @SerialName("net_after_known_refunds") val netAfterKnownRefunds: Double,
    @SerialName("unknown_historical_refund_orders") val unknownHistoricalRefundOrders: Int
)

@Serializable
data class ReportCapacity(
    val capacity: Int? = null,
    val sold: Int,
    @SerialName("sell_through_percent") val sellThroughPercent: Double? = null
)

@Serializable
data class DailyReportPoint(
    val date: String,
    @SerialName("paid_orders") val paidOrders: Int,
    @SerialName("gross_paid") val grossPaid: Double,
    val refunds: Double,
    val scans: Int,
    @SerialName("manual_check_ins") val manualCheckIns: Int
)

@Serializable
data class TicketTypeReport(
    val type: String,
    val status: String,
    val orders: Int,
    val quantity: Int
)

@Serializable
data class ReportingOrderEnvelope(
    val data: ReportingOrderPage
)

@Serializable
data class ReportingOrderPage(
    val data: List<ReportingOrder>,
    @SerialName("current_page") val currentPage: Int,
    @SerialName("last_page") val lastPage: Int
)

@Serializable
data class ReportingOrder(
    val id: Int,
    val event: String? = null,
    @SerialName("order_date") val orderDate: String? = null,
    @SerialName("event_date") val eventDate: String? = null,
    @SerialName("buyer_name") val buyerName: String? = null,
    @SerialName("buyer_email") val buyerEmail: String? = null,
    val status: String,
    val tickets: List<ReportingOrderTicket>,
    val quantity: Int,
    val amount: Double,
    val currency: String,
    @SerialName("payment_method") val paymentMethod: String? = null,
    @SerialName("transaction_reference") val transactionReference: String? = null
)

@Serializable
data class ReportingOrderTicket(
    val type: String,
    val quantity: Int
)
