package com.planify.app.ui.screens

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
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
import com.planify.app.LocalAppSettings
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.Event
import com.planify.app.util.DateFormatters
import com.planify.app.ui.components.MobileEmptyState
import com.planify.app.ui.components.MobileErrorState
import com.planify.app.ui.components.MobileLoadingState
import com.planify.app.ui.components.PlanifyListCard

@Composable
fun EventsListScreen(navController: NavController, canManageResources: Boolean = false) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val appSettings = LocalAppSettings.current
    val instance = instanceStore.activeInstance()

    var events by remember { mutableStateOf<List<Event>>(emptyList()) }
    var isLoading by remember { mutableStateOf(false) }
    var errorMessage by remember { mutableStateOf<String?>(null) }
    var retryCount by remember { mutableIntStateOf(0) }

    LaunchedEffect(instance?.id, retryCount) {
        if (instance == null) return@LaunchedEffect
        isLoading = true
        try {
            events = repositories.eventRepository.listEvents(instance)
            errorMessage = null
        } catch (e: Exception) {
            errorMessage = e.message
        } finally {
            isLoading = false
        }
    }

    Scaffold(
        floatingActionButton = {
            if (instance != null && canManageResources) {
                FloatingActionButton(onClick = { navController.navigate("events/new") }) {
                    Icon(Icons.Filled.Add, contentDescription = "Add")
                }
            }
        }
    ) { padding ->
        Column(modifier = Modifier.fillMaxSize().padding(padding)) {
            if (isLoading && events.isEmpty()) {
                MobileLoadingState(message = "Loading events...")
            } else if (errorMessage != null && events.isEmpty()) {
                MobileErrorState(
                    message = errorMessage ?: "Unknown error",
                    onRetry = { retryCount++ }
                )
            } else if (events.isEmpty()) {
                MobileEmptyState(
                    title = "No events yet",
                    message = if (canManageResources) "Create an event to start scheduling." else "No events are available."
                )
            } else {
                LazyColumn(
                    modifier = Modifier.fillMaxSize(),
                    contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    items(events) { event ->
                        EventRow(event = event, timeZoneId = appSettings.timeZoneId) {
                            navController.navigate("events/detail/${event.id}")
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun EventRow(event: Event, timeZoneId: String, onClick: () -> Unit) {
    PlanifyListCard(
        modifier = Modifier
            .clickable { onClick() }
    ) {
        Text(event.name, style = MaterialTheme.typography.titleMedium)
        Text(DateFormatters.formatDisplay(event.startAt, timeZoneId), style = MaterialTheme.typography.bodySmall)
        Text(event.venueDisplayDescription, style = MaterialTheme.typography.bodySmall)
    }
}
