package com.planify.app.ui.screens

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.clickable
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.Place
import androidx.compose.material.icons.filled.Photo
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Button
import androidx.compose.material3.TextButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.Alignment
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.draw.clip
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import androidx.navigation.NavController
import coil.compose.SubcomposeAsyncImage
import com.planify.app.LocalAppSettings
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalRepositories
import com.planify.app.data.model.Event
import com.planify.app.data.model.nextEvent
import com.planify.app.util.DateFormatters
import com.planify.app.util.buildAbsoluteUrl
import com.planify.app.ui.components.MobileEmptyState
import com.planify.app.ui.components.MobileErrorState
import com.planify.app.ui.components.MobileLoadingState
import com.planify.app.ui.components.PlanifyListCard
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.datetime.Clock
import kotlinx.datetime.Instant

@Composable
fun EventsListScreen(navController: NavController, canManageResources: Boolean = false) {
    val instanceStore = LocalInstanceStore.current
    val repositories = LocalRepositories.current
    val appSettings = LocalAppSettings.current
    val instance = instanceStore.activeInstance()
    val eventLayout by appSettings.eventLayout.collectAsState()
    val startScreen by appSettings.startScreen.collectAsState()
    val lifecycle = LocalLifecycleOwner.current.lifecycle
    var showingAllEvents by remember(instance?.id, startScreen) { mutableStateOf(false) }
    val showingToday = startScreen == "today" && !showingAllEvents
    BackHandler(enabled = startScreen == "today" && showingAllEvents) {
        showingAllEvents = false
    }

    var events by remember(instance?.id) { mutableStateOf<List<Event>>(emptyList()) }
    var isLoading by remember(instance?.id) { mutableStateOf(false) }
    var errorMessage by remember(instance?.id) { mutableStateOf<String?>(null) }
    var retryCount by remember { mutableIntStateOf(0) }
    var now by remember { mutableStateOf(Clock.System.now()) }

    LaunchedEffect(lifecycle, eventLayout, showingToday) {
        if (eventLayout == "editorial" || showingToday) {
            lifecycle.repeatOnLifecycle(Lifecycle.State.STARTED) {
                while (isActive) {
                    now = Clock.System.now()
                    delay(60_000)
                }
            }
        }
    }

    LaunchedEffect(instance?.id, retryCount) {
        if (instance == null) return@LaunchedEffect
        isLoading = true
        try {
            events = repositories.eventRepository.listEvents(instance)
            errorMessage = null
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            errorMessage = e.message ?: "Unable to load events."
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
            if (showingToday) {
                TodayHome(
                    instanceName = instance?.displayName.orEmpty(),
                    baseUrl = instance?.baseUrl,
                    timeZoneId = appSettings.timeZoneId,
                    events = events,
                    now = now,
                    isLoading = isLoading,
                    errorMessage = errorMessage,
                    canManageResources = canManageResources,
                    onRetry = { retryCount++ },
                    onShowAll = { showingAllEvents = true },
                    onEventClick = { navController.navigate("events/detail/${it.id}") }
                )
            } else {
                if (startScreen == "today") {
                    TextButton(onClick = { showingAllEvents = false }) { Text("Back to Today") }
                }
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
                        if (errorMessage != null) {
                            item {
                                MobileErrorState(
                                    message = "Showing previously loaded events. ${errorMessage.orEmpty()}",
                                    onRetry = { retryCount++ }
                                )
                            }
                        }
                        if (eventLayout == "editorial") {
                            item {
                                Column(modifier = Modifier.padding(vertical = 16.dp)) {
                                    Text("YOUR EVENTS", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                    Text("Make room for moments.", style = MaterialTheme.typography.headlineLarge.copy(fontFamily = FontFamily.Serif))
                                    Text("Your events, all in one place.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                }
                            }
                            item {
                                Text("NEXT UP", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                            }
                            val next = nextEvent(events, now)
                            if (next != null) {
                                item(key = "next-event") {
                                    EventRow(event = next, baseUrl = instance?.baseUrl, timeZoneId = appSettings.timeZoneId, editorial = true) {
                                        navController.navigate("events/detail/${next.id}")
                                    }
                                }
                            } else {
                                item {
                                    Text("No upcoming events", style = MaterialTheme.typography.titleMedium)
                                }
                            }
                            item {
                                Text("ALL EVENTS", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(top = 12.dp))
                            }
                        }
                        items(events, key = { "event-${it.id}" }) { event ->
                            EventRow(event = event, baseUrl = instance?.baseUrl, timeZoneId = appSettings.timeZoneId, editorial = eventLayout == "editorial") {
                                navController.navigate("events/detail/${event.id}")
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun TodayHome(
    instanceName: String,
    baseUrl: String?,
    timeZoneId: String,
    events: List<Event>,
    now: Instant,
    isLoading: Boolean,
    errorMessage: String?,
    canManageResources: Boolean,
    onRetry: () -> Unit,
    onShowAll: () -> Unit,
    onEventClick: (Event) -> Unit
) {
    LazyColumn(
        modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
        verticalArrangement = Arrangement.spacedBy(10.dp)
    ) {
        item {
            Column(modifier = Modifier.padding(vertical = 16.dp)) {
                Text(instanceName, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Text("Make room for moments.", style = MaterialTheme.typography.headlineLarge.copy(fontFamily = FontFamily.Serif))
                Text("Your next event, ready when you are.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
        if (isLoading && events.isEmpty()) {
            item { MobileLoadingState(message = "Loading events...") }
        } else if (errorMessage != null) {
            item {
                MobileErrorState(
                    message = if (events.isEmpty()) errorMessage else "Showing previously loaded events. $errorMessage",
                    onRetry = onRetry
                )
            }
        } else if (events.isEmpty()) {
            item {
                MobileEmptyState(
                    title = "No events yet",
                    message = if (canManageResources) "Create an event to start scheduling." else "No events are available."
                )
            }
        }
        if (events.isNotEmpty()) {
            item {
                Text("NEXT UP", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            val next = nextEvent(events, now)
            if (next != null) {
                item {
                    EventRow(event = next, baseUrl = baseUrl, timeZoneId = timeZoneId, editorial = true) {
                        onEventClick(next)
                    }
                }
            } else {
                item { Text("No upcoming events", style = MaterialTheme.typography.titleMedium) }
            }
        }
        item {
            Button(onClick = onShowAll, modifier = Modifier.fillMaxWidth()) {
                Text("View all events")
            }
        }
    }
}

@Composable
private fun EventRow(event: Event, baseUrl: String?, timeZoneId: String, editorial: Boolean, onClick: () -> Unit) {
    PlanifyListCard(
        modifier = Modifier
            .clickable(role = Role.Button, onClickLabel = "View event", onClick = onClick)
    ) {
        if (editorial) {
            val flyer = event.flyerImageUrl?.takeIf { it.isNotBlank() }
            if (flyer != null && baseUrl != null) {
                SubcomposeAsyncImage(
                    model = buildAbsoluteUrl(baseUrl, flyer),
                    contentDescription = null,
                    contentScale = ContentScale.Crop,
                    loading = { FlyerPlaceholder() },
                    error = { FlyerPlaceholder() },
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(180.dp)
                        .clip(RoundedCornerShape(10.dp))
                        .background(MaterialTheme.colorScheme.surfaceContainerHigh)
                )
            }
            Spacer(modifier = Modifier.height(12.dp))
        }
        Text(event.name, style = if (editorial) MaterialTheme.typography.headlineSmall.copy(fontFamily = FontFamily.Serif) else MaterialTheme.typography.titleMedium)
        if (editorial) {
            Spacer(modifier = Modifier.height(12.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                Icon(Icons.Filled.DateRange, contentDescription = null, modifier = Modifier.size(18.dp), tint = MaterialTheme.colorScheme.onSurfaceVariant)
                Text(DateFormatters.formatDisplay(event.startAt, timeZoneId), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            Spacer(modifier = Modifier.height(6.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                Icon(Icons.Filled.Place, contentDescription = null, modifier = Modifier.size(18.dp), tint = MaterialTheme.colorScheme.onSurfaceVariant)
                Text(event.venueDisplayDescription, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            Spacer(modifier = Modifier.height(12.dp))
        } else {
            Text(DateFormatters.formatDisplay(event.startAt, timeZoneId), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            Text(event.venueDisplayDescription, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@Composable
private fun FlyerPlaceholder() {
    Box(modifier = Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
        Icon(Icons.Filled.Photo, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}
