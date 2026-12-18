package com.planify.app.ui.screens

import android.content.Intent
import androidx.core.content.FileProvider
import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import com.planify.app.LocalHttpClient
import com.planify.app.LocalInstanceStore
import com.planify.app.data.model.CurrencyReport
import com.planify.app.data.model.DailyReportPoint
import com.planify.app.data.model.ReportingData
import com.planify.app.data.model.ReportingOrder
import com.planify.app.data.repository.ReportingRepository
import java.time.LocalDate
import java.io.File
import kotlinx.coroutines.launch

@Composable
fun ReportsScreen() {
    val instance = LocalInstanceStore.current.activeInstance()
    val httpClient = LocalHttpClient.current
    val repository = remember(httpClient) { ReportingRepository(httpClient) }
    val defaultFrom = remember { LocalDate.now().minusDays(29).toString() }
    var report by remember(instance?.id) { mutableStateOf<ReportingData?>(null) }
    var orders by remember(instance?.id) { mutableStateOf(emptyList<ReportingOrder>()) }
    var orderPage by remember(instance?.id) { mutableStateOf(0) }
    var lastOrderPage by remember(instance?.id) { mutableStateOf(1) }
    var isLoadingOrders by remember { mutableStateOf(false) }
    var orderError by remember { mutableStateOf<String?>(null) }
    var selectedEventId by remember(instance?.id) { mutableStateOf<Int?>(null) }
    var from by remember(instance?.id) { mutableStateOf(defaultFrom) }
    var to by remember(instance?.id) { mutableStateOf(LocalDate.now().toString()) }
    var period by remember(instance?.id) { mutableStateOf("last_30_days") }
    var ticketType by remember(instance?.id) { mutableStateOf("") }
    var status by remember(instance?.id) { mutableStateOf("all") }
    var attendanceSource by remember(instance?.id) { mutableStateOf("all") }
    var isLoading by remember { mutableStateOf(false) }
    var isExporting by remember { mutableStateOf(false) }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var exportError by remember { mutableStateOf<String?>(null) }
    var eventMenuExpanded by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current

    fun refresh() {
        if (instance == null) {
            errorMessage = "Select a server to view reports."
            return
        }
        scope.launch {
            isLoading = true
            errorMessage = null
            orders = emptyList()
            orderPage = 0
            orderError = null
            try {
                report = repository.fetch(selectedEventId, from, to, period, ticketType, status, attendanceSource, instance)
                isLoadingOrders = true
                try {
                    val page = repository.fetchOrders(
                        selectedEventId, from, to, period, ticketType, status, 1, instance
                    )
                    orders = page.data
                    orderPage = page.currentPage
                    lastOrderPage = page.lastPage
                } catch (e: Exception) {
                    orderError = e.message ?: "Unable to load report orders."
                } finally {
                    isLoadingOrders = false
                }
            } catch (e: Exception) {
                errorMessage = e.message ?: "Unable to load reports."
            } finally {
                isLoading = false
            }
        }
    }

    fun loadMoreOrders() {
        if (instance == null || isLoadingOrders || orderPage >= lastOrderPage) return
        scope.launch {
            isLoadingOrders = true
            orderError = null
            try {
                val page = repository.fetchOrders(
                    selectedEventId, from, to, period, ticketType, status, orderPage + 1, instance
                )
                orders = orders + page.data
                orderPage = page.currentPage
                lastOrderPage = page.lastPage
            } catch (e: Exception) {
                orderError = e.message ?: "Unable to load more report orders."
            } finally {
                isLoadingOrders = false
            }
        }
    }

    androidx.compose.runtime.LaunchedEffect(instance?.id) { refresh() }

    Column(
        modifier = Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        Text("Reports", style = MaterialTheme.typography.headlineMedium)
        Box {
            Button(onClick = { eventMenuExpanded = true }, modifier = Modifier.fillMaxWidth()) {
                Text(report?.events?.firstOrNull { it.id == selectedEventId }?.name ?: "All authorized events")
            }
            DropdownMenu(expanded = eventMenuExpanded, onDismissRequest = { eventMenuExpanded = false }) {
                DropdownMenuItem(
                    text = { Text("All authorized events") },
                    onClick = {
                        selectedEventId = null
                        eventMenuExpanded = false
                    }
                )
                report?.events?.forEach { event ->
                    DropdownMenuItem(
                        text = { Text(event.name) },
                        onClick = {
                            selectedEventId = event.id
                            eventMenuExpanded = false
                        }
                    )
                }
            }
        }
        FilterSelector(
            label = "Date range",
            selected = period,
            options = listOf(
                "today" to "Today",
                "last_7_days" to "Last 7 days",
                "last_30_days" to "Last 30 days",
                "last_90_days" to "Last 90 days",
                "this_month" to "This month",
                "last_month" to "Last month",
                "custom" to "Custom dates"
            ),
            onSelected = { period = it }
        )
        if (period == "custom") {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(
                    value = from,
                    onValueChange = { from = it; period = "custom" },
                    label = { Text("From (YYYY-MM-DD)") },
                    modifier = Modifier.weight(1f),
                    singleLine = true
                )
                OutlinedTextField(
                    value = to,
                    onValueChange = { to = it; period = "custom" },
                    label = { Text("To (YYYY-MM-DD)") },
                    modifier = Modifier.weight(1f),
                    singleLine = true
                )
            }
        } else {
            report?.let {
                Text("Displayed range: ${it.filters.from} to ${it.filters.to}", style = MaterialTheme.typography.bodySmall)
            }
        }
        FilterSelector(
            label = "Ticket type",
            selected = ticketType,
            options = listOf("" to "All ticket types") + (report?.options?.ticketTypes ?: emptyList()).map { it to it },
            onSelected = { ticketType = it }
        )
        FilterSelector(
            label = "Order status",
            selected = status,
            options = listOf("all" to "All statuses") + (report?.options?.statuses ?: listOf("paid", "unpaid", "cancelled", "refunded", "expired")).map { it to it.replaceFirstChar(Char::uppercase) },
            onSelected = { status = it }
        )
        FilterSelector(
            label = "Attendance series",
            selected = attendanceSource,
            options = listOf(
                "all" to "Scans and manual check-ins",
                "scans" to "Scans only",
                "manual_check_ins" to "Manual check-ins only"
            ),
            onSelected = { attendanceSource = it }
        )
        Button(onClick = { refresh() }, enabled = !isLoading, modifier = Modifier.fillMaxWidth()) {
            Text("Apply filters")
        }
        Button(
            onClick = {
                if (instance == null) {
                    exportError = "Select a server before exporting."
                } else {
                    scope.launch {
                        isExporting = true
                        exportError = null
                        try {
                            val bytes = repository.exportCsv(
                                selectedEventId, from, to, period, ticketType, status, attendanceSource, instance
                            )
                            val directory = File(context.cacheDir, "reports")
                            check(directory.mkdirs() || directory.isDirectory) { "Unable to prepare the report export." }
                            val file = File(directory, "planify-report-orders.csv")
                            file.writeBytes(bytes)
                            val uri = FileProvider.getUriForFile(
                                context,
                                "${context.packageName}.fileprovider",
                                file
                            )
                            val sendIntent = Intent(Intent.ACTION_SEND).apply {
                                type = "text/csv"
                                putExtra(Intent.EXTRA_STREAM, uri)
                                addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                            }
                            context.startActivity(Intent.createChooser(sendIntent, "Share filtered orders"))
                        } catch (e: Exception) {
                            exportError = e.message ?: "Unable to export report orders."
                        } finally {
                            isExporting = false
                        }
                    }
                }
            },
            enabled = !isExporting && !isLoading,
            modifier = Modifier.fillMaxWidth()
        ) {
            Text(if (isExporting) "Preparing export…" else "Share filtered orders (CSV)")
        }

        if (isLoading) CircularProgressIndicator(modifier = Modifier.align(Alignment.CenterHorizontally))
        errorMessage?.let { Text(it, color = MaterialTheme.colorScheme.error) }
        exportError?.let { Text(it, color = MaterialTheme.colorScheme.error) }
        report?.let { reportData ->
            Text("Dates use ${reportData.filters.timezone}. Sales use order date; refunds use refund date.", style = MaterialTheme.typography.bodySmall)
            if (reportData.currencies.isEmpty()) {
                Text("No sales or attendance activity was found for this period.")
            } else {
                reportData.currencies.toSortedMap().forEach { (currency, currencyReport) ->
                    CurrencyReportContent(currency, currencyReport)
                }
            }
            Text("Order details", style = MaterialTheme.typography.titleLarge)
            if (orders.isEmpty() && !isLoadingOrders) {
                Text("No orders match these filters.")
            }
            orders.forEach { order ->
                Column(
                    modifier = Modifier.fillMaxWidth().clip(RoundedCornerShape(8.dp))
                        .background(MaterialTheme.colorScheme.surfaceVariant).padding(12.dp),
                    verticalArrangement = Arrangement.spacedBy(4.dp)
                ) {
                    Text(order.buyerName ?: "Order #${order.id}", style = MaterialTheme.typography.titleMedium)
                    order.buyerEmail?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
                    Text("${order.status.replaceFirstChar(Char::uppercase)} · ${order.quantity} tickets · ${money(order.amount)} ${order.currency}")
                    Text(order.tickets.joinToString(", ") { "${it.type} × ${it.quantity}" }, style = MaterialTheme.typography.bodySmall)
                    order.event?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
                    Text(order.orderDate ?: "Order date unavailable", style = MaterialTheme.typography.bodySmall)
                }
            }
            if (isLoadingOrders) CircularProgressIndicator(modifier = Modifier.align(Alignment.CenterHorizontally))
            orderError?.let { Text(it, color = MaterialTheme.colorScheme.error) }
            if (orderPage < lastOrderPage) {
                Button(onClick = { loadMoreOrders() }, enabled = !isLoadingOrders, modifier = Modifier.fillMaxWidth()) {
                    Text("Load more orders")
                }
            }
        }
    }
}

@Composable
private fun FilterSelector(
    label: String,
    selected: String,
    options: List<Pair<String, String>>,
    onSelected: (String) -> Unit
) {
    var expanded by remember { mutableStateOf(false) }
    val selectedLabel = options.firstOrNull { it.first == selected }?.second ?: options.firstOrNull()?.second.orEmpty()
    Box {
        Button(onClick = { expanded = true }, modifier = Modifier.fillMaxWidth()) {
            Text("$label: $selectedLabel")
        }
        DropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
            options.forEach { (value, title) ->
                DropdownMenuItem(
                    text = { Text(title) },
                    onClick = {
                        onSelected(value)
                        expanded = false
                    }
                )
            }
        }
    }
}

@Composable
private fun CurrencyReportContent(currency: String, report: CurrencyReport) {
    Column(
        modifier = Modifier.fillMaxWidth().clip(RoundedCornerShape(12.dp)).background(MaterialTheme.colorScheme.surfaceVariant).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        Text("$currency report", style = MaterialTheme.typography.titleLarge)
        Text("Gross paid: ${money(report.metrics.grossPaid)} $currency")
        Text("Paid orders: ${report.metrics.paidOrders}")
        Text("Known refunds: ${money(report.metrics.actualRefundsForOrderCohort)} $currency")
        Text("Net after known refunds: ${money(report.metrics.netAfterKnownRefunds)} $currency")

        if (report.metrics.unknownHistoricalRefundOrders > 0) {
            Text(
                "${report.metrics.unknownHistoricalRefundOrders} historical refunded order(s) have no recorded amount; net is incomplete.",
                color = MaterialTheme.colorScheme.error
            )
        }

        Text("Paid orders per day", style = MaterialTheme.typography.titleMedium)
        DailyBarChart(
            points = report.daily,
            value = { it.paidOrders.toDouble() },
            description = "Paid orders"
        )

        Text("Revenue and refunds per day", style = MaterialTheme.typography.titleMedium)
        GroupedBarChart(report.daily, first = { it.grossPaid }, second = { it.refunds }, firstLabel = "Revenue", secondLabel = "Refunds")
        Legend(Color(0xFF2E7D32), "Revenue")
        Legend(Color(0xFFC62828), "Refunds")

        Text("Attendance activity per day", style = MaterialTheme.typography.titleMedium)
        GroupedBarChart(report.daily, first = { it.scans.toDouble() }, second = { it.manualCheckIns.toDouble() }, firstLabel = "Scans", secondLabel = "Manual check-ins")
        Legend(Color(0xFF1565C0), "Scans")
        Legend(Color(0xFFEF6C00), "Manual check-ins")
        Text("Scans and manual check-ins are separate records and are not combined.", style = MaterialTheme.typography.bodySmall)

        Text("Orders by ticket type and status", style = MaterialTheme.typography.titleMedium)
        report.ticketTypes.groupBy { it.type }.toSortedMap().forEach { (type, rows) ->
            Text(type)
            Row(
                modifier = Modifier.fillMaxWidth().height(18.dp).clip(RoundedCornerShape(4.dp)).background(MaterialTheme.colorScheme.surface),
                horizontalArrangement = Arrangement.Start
            ) {
                rows.filter { it.orders > 0 }.forEach { row ->
                    Box(
                        modifier = Modifier.weight(row.orders.toFloat()).fillMaxSize().background(statusColor(row.status))
                            .semantics { contentDescription = "${row.status}: ${row.orders} orders" }
                    )
                }
            }
            Text(rows.joinToString(" · ") { "${it.status}: ${it.orders} orders, ${it.quantity} tickets" }, style = MaterialTheme.typography.bodySmall)
        }
        Row(
            modifier = Modifier.horizontalScroll(rememberScrollState()),
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            listOf("paid", "unpaid", "cancelled", "expired", "refunded").forEach { status ->
                Legend(statusColor(status), status.replaceFirstChar { it.uppercase() })
            }
        }

        if (report.capacity.capacity != null) {
            Text("Current capacity: ${report.capacity.sold} / ${report.capacity.capacity}")
            LinearProgressIndicator(
                progress = {
                    (report.capacity.sold.toFloat() / report.capacity.capacity.coerceAtLeast(1)).coerceIn(0f, 1f)
                },
                modifier = Modifier.fillMaxWidth()
            )
            Text("${report.capacity.sellThroughPercent ?: 0.0}% sell-through (current capacity)", style = MaterialTheme.typography.bodySmall)
        } else {
            Text("Current capacity is unlimited or unknown. ${report.capacity.sold} tickets sold.")
        }
    }
}

@Composable
private fun DailyBarChart(points: List<DailyReportPoint>, value: (DailyReportPoint) -> Double, description: String) {
    val maximum = points.maxOfOrNull(value)?.coerceAtLeast(1.0) ?: 1.0
    Row(
        modifier = Modifier.fillMaxWidth().height(130.dp).horizontalScroll(rememberScrollState())
            .semantics {
                contentDescription = points.joinToString("; ") { "${it.date}: ${value(it).toInt()} $description" }
            },
        horizontalArrangement = Arrangement.spacedBy(6.dp),
        verticalAlignment = Alignment.Bottom
    ) {
        points.forEach { point ->
            Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Bottom) {
                Box(
                    modifier = Modifier.width(14.dp).height((90 * value(point) / maximum).coerceAtLeast(2.0).dp)
                        .clip(RoundedCornerShape(topStart = 3.dp, topEnd = 3.dp)).background(Color(0xFF3949AB))
                )
                Text(point.date.takeLast(2), style = MaterialTheme.typography.labelSmall)
            }
        }
    }
}

@Composable
private fun GroupedBarChart(
    points: List<DailyReportPoint>,
    first: (DailyReportPoint) -> Double,
    second: (DailyReportPoint) -> Double,
    firstLabel: String,
    secondLabel: String
) {
    val maximum = points.maxOfOrNull { maxOf(first(it), second(it)) }?.coerceAtLeast(1.0) ?: 1.0
    Row(
        modifier = Modifier.fillMaxWidth().height(130.dp).horizontalScroll(rememberScrollState())
            .semantics {
                contentDescription = points.joinToString("; ") {
                    "${it.date}: ${firstLabel.lowercase()} ${first(it).toInt()}, ${secondLabel.lowercase()} ${second(it).toInt()}"
                }
            },
        horizontalArrangement = Arrangement.spacedBy(6.dp),
        verticalAlignment = Alignment.Bottom
    ) {
        points.forEach { point ->
            Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Bottom) {
                Row(verticalAlignment = Alignment.Bottom, horizontalArrangement = Arrangement.spacedBy(2.dp)) {
                    bar(first(point), maximum, if (firstLabel == "Revenue") Color(0xFF2E7D32) else Color(0xFF1565C0))
                    bar(second(point), maximum, if (secondLabel == "Refunds") Color(0xFFC62828) else Color(0xFFEF6C00))
                }
                Text(point.date.takeLast(2), style = MaterialTheme.typography.labelSmall)
            }
        }
    }
}

@Composable
private fun bar(value: Double, maximum: Double, color: Color) {
    Box(
        modifier = Modifier.width(8.dp).height((90 * value / maximum).coerceAtLeast(2.0).dp)
            .clip(RoundedCornerShape(topStart = 3.dp, topEnd = 3.dp)).background(color)
    )
}

@Composable
private fun Legend(color: Color, label: String) {
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(4.dp)) {
        Box(Modifier.size(10.dp).background(color))
        Text(label, style = MaterialTheme.typography.bodySmall)
    }
}

private fun statusColor(status: String): Color = when (status) {
    "paid" -> Color(0xFF2E7D32)
    "unpaid" -> Color(0xFFEF6C00)
    "cancelled" -> Color(0xFF546E7A)
    "expired" -> Color(0xFF6A1B9A)
    "refunded" -> Color(0xFFC62828)
    else -> Color.Gray
}

private fun money(amount: Double): String = "%.2f".format(amount)
