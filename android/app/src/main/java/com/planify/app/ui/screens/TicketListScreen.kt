package com.planify.app.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.navigation.NavController
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.TicketSale
import com.planify.app.ui.components.MobileEmptyState
import com.planify.app.ui.components.MobileErrorState
import com.planify.app.ui.components.MobileLoadingState
import com.planify.app.ui.components.PlanifyListCard

@Composable
fun TicketListScreen(navController: NavController) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val instance = instanceStore.activeInstance()

    var query by remember { mutableStateOf("") }
    var items by remember { mutableStateOf<List<TicketSale>>(emptyList()) }
    var isLoading by remember { mutableStateOf(false) }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var retryCount by remember { mutableIntStateOf(0) }

    LaunchedEffect(instance?.id, query, retryCount) {
        if (instance == null) return@LaunchedEffect
        isLoading = true
        try {
            items = repositories.ticketRepository.search(null, query.ifBlank { null }, instance)
            errorMessage = null
        } catch (e: Exception) {
            errorMessage = e.message
        } finally {
            isLoading = false
        }
    }

    Column(modifier = Modifier.fillMaxSize().padding(16.dp)) {
        OutlinedTextField(
            value = query,
            onValueChange = { query = it },
            label = { Text("Search tickets") },
            modifier = Modifier.fillMaxWidth()
        )

        if (isLoading && items.isEmpty()) {
            MobileLoadingState(message = "Loading tickets...")
        } else if (errorMessage != null && items.isEmpty()) {
            MobileErrorState(
                message = errorMessage ?: "Unknown error",
                onRetry = { retryCount++ }
            )
        } else if (items.isEmpty()) {
            MobileEmptyState(
                title = if (query.isBlank()) "No tickets yet" else "No matching tickets",
                message = if (query.isBlank()) "Ticket sales will appear here." else "Try a different name, email, or code."
            )
        } else {
            LazyColumn(
                modifier = Modifier.fillMaxSize(),
                contentPadding = PaddingValues(top = 12.dp),
                verticalArrangement = Arrangement.spacedBy(10.dp)
            ) {
                items(items) { sale ->
                    PlanifyListCard(
                        modifier = Modifier.clickable { navController.navigate("tickets/detail/${sale.id}") }
                    ) {
                        Text("${sale.name} (${sale.displayStatus})", style = MaterialTheme.typography.titleMedium)
                        Text(sale.email, style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
        }
    }
}
