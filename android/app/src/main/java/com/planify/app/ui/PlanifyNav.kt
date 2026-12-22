package com.planify.app.ui

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.CalendarToday
import androidx.compose.material.icons.filled.BarChart
import androidx.compose.material.icons.filled.ConfirmationNumber
import androidx.compose.material.icons.filled.Groups
import androidx.compose.material.icons.filled.LocationCity
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationRail
import androidx.compose.material3.NavigationRailItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.ui.Alignment
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.unit.dp
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.NavHostController
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import com.planify.app.LocalInstanceStore
import com.planify.app.LocalApiKeyStore
import com.planify.app.LocalHttpClient
import com.planify.app.LocalAppSettings
import com.planify.app.data.network.MobileAccountResponse
import com.planify.app.data.network.MobilePermissions
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.compose.LocalLifecycleOwner
import kotlinx.coroutines.CancellationException
import androidx.compose.runtime.collectAsState
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.Button
import com.planify.app.ui.screens.*

sealed class TabDestination(val route: String, val label: String, val icon: ImageVector) {
    object Events : TabDestination("events", "Events", Icons.Filled.CalendarToday)
    object Venues : TabDestination("venues", "Venues", Icons.Filled.LocationCity)
    object Tickets : TabDestination("tickets", "Tickets", Icons.Filled.ConfirmationNumber)
    object Reports : TabDestination("reports", "Reports", Icons.Filled.BarChart)
    object Settings : TabDestination("settings", "Settings", Icons.Filled.Settings)
}

@Composable
fun PlanifyNav() {
    val navController = rememberNavController()
    val instanceStore = LocalInstanceStore.current
    val activeId by instanceStore.activeInstanceId.collectAsState()
    val instances by instanceStore.instances.collectAsState()
    val active = instanceStore.activeInstance()
    val credentials = LocalApiKeyStore.current
    val revision by credentials.sessionRevision.collectAsState()
    val http = LocalHttpClient.current
    val startScreen by LocalAppSettings.current.startScreen.collectAsState()
    val lifecycle = LocalLifecycleOwner.current.lifecycle
    var resumeCount by remember { mutableIntStateOf(0) }
    var retryCount by remember { mutableIntStateOf(0) }
    var permissions by remember(active?.id, revision) { mutableStateOf<MobilePermissions?>(null) }
    var permissionError by remember(active?.id, revision) { mutableStateOf<String?>(null) }
    val signedIn = active != null && (credentials.session(active) != null || credentials.load(active) != null)
    DisposableEffect(lifecycle) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) resumeCount++
        }
        lifecycle.addObserver(observer)
        onDispose { lifecycle.removeObserver(observer) }
    }
    LaunchedEffect(active?.id, revision, resumeCount, retryCount) {
        permissions = null
        permissionError = null
        if (active != null && signedIn) {
            try {
                permissions = http.request<MobileAccountResponse>("auth/me", instance = active).permissions
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                permissionError = e.message ?: "Unknown error"
            }
        }
    }
    val tabs = listOfNotNull(
        TabDestination.Events,
        TabDestination.Venues.takeIf { permissions?.resources_view == true },
        TabDestination.Tickets.takeIf { permissions?.resources_view == true },
        TabDestination.Reports.takeIf { permissions?.reports_view == true },
        TabDestination.Settings
    )
    LaunchedEffect(active?.id, revision) {
        val target = if (active != null) TabDestination.Events.route else "onboarding"
        navController.navigate(target) {
            popUpTo(navController.graph.findStartDestination().id) { inclusive = true }
        }
    }

    BoxWithConstraints(Modifier.fillMaxSize()) {
        val useNavigationRail = shouldUseNavigationRail(maxWidth)
        Scaffold(
            topBar = {
                permissionError?.let { message ->
                    Column {
                        Text("Unable to load permissions: $message")
                        Button(onClick = { retryCount++ }) { Text("Retry") }
                    }
                }
            },
            bottomBar = {
                if (signedIn && !useNavigationRail) {
                    BottomNavBar(navController, tabs, startScreen == "today")
                }
            }
        ) { padding ->
            Row(Modifier.fillMaxSize().padding(padding)) {
                if (signedIn && useNavigationRail) {
                    TabletNavigationRail(navController, tabs, startScreen == "today")
                }
                Box(
                    modifier = Modifier.weight(1f).fillMaxHeight(),
                    contentAlignment = Alignment.TopCenter
                ) {
                    NavHost(
                        navController = navController,
                        startDestination = if (active == null) "onboarding" else TabDestination.Events.route,
                        modifier = Modifier.fillMaxHeight().widthIn(max = tabletContentMaxWidth).fillMaxWidth()
                    ) {
                        composable("onboarding") {
                            InstanceOnboardingScreen(onAddServer = { navController.navigate("settings/add-server") })
                        }
                        composable(TabDestination.Events.route) {
                            if (active != null && credentials.session(active) == null && credentials.load(active) == null) {
                                Column(Modifier.fillMaxSize().padding(24.dp)) {
                                    AccountSignIn(active)
                                    Button(onClick = { navController.navigate("settings") }) { Text("Server Settings") }
                                }
                            } else {
                                EventsListScreen(navController, permissions?.resources_manage == true)
                            }
                        }
                        composable("events/detail/{eventId}") { backStack ->
                            val eventId = backStack.arguments?.getString("eventId") ?: ""
                            EventDetailScreen(navController, eventId)
                        }
                        composable("events/chat/{eventId}") { backStack ->
                            val eventId = backStack.arguments?.getString("eventId") ?: ""
                            EventChatScreen(eventId)
                        }
                        composable("events/new") {
                            if (permissions?.resources_manage == true) EventFormScreen(navController, null)
                        }
                        composable("events/edit/{eventId}") { backStack ->
                            val eventId = backStack.arguments?.getString("eventId") ?: ""
                            EventFormScreen(navController, eventId)
                        }

                        composable(TabDestination.Venues.route) {
                            if (permissions?.resources_view == true) {
                                VenueListScreen(navController, permissions?.resources_manage == true)
                            }
                        }
                        composable("venues/detail/{venueId}") { backStack ->
                            val id = backStack.arguments?.getString("venueId") ?: "0"
                            if (permissions?.resources_view == true) {
                                VenueDetailScreen(navController, id.toInt(), permissions?.resources_manage == true)
                            }
                        }
                        composable("venues/new") {
                            if (permissions?.resources_manage == true) VenueFormScreen(navController, null)
                        }
                        composable("venues/edit/{venueId}") { backStack ->
                            val id = backStack.arguments?.getString("venueId") ?: "0"
                            if (permissions?.resources_manage == true) VenueFormScreen(navController, id.toInt())
                        }

                        composable(TabDestination.Tickets.route) {
                            if (permissions?.resources_view == true) TicketListScreen(navController)
                        }
                        composable(TabDestination.Reports.route) {
                            if (permissions?.reports_view == true) ReportsScreen()
                        }
                        composable("tickets/detail/{ticketId}") { backStack ->
                            val id = backStack.arguments?.getString("ticketId") ?: "0"
                            if (permissions?.resources_view == true) {
                                TicketDetailScreen(navController, id.toInt(), permissions?.resources_manage == true)
                            }
                        }

                        composable(TabDestination.Settings.route) { SettingsScreen(navController) }
                        composable("settings/add-server") {
                            ServerFormScreen(navController, null)
                        }
                        composable("settings/edit-server/{serverId}") { backStack ->
                            val id = backStack.arguments?.getString("serverId") ?: ""
                            ServerFormScreen(navController, id)
                        }

                        composable("scanner/{eventId}") { backStack ->
                            val eventId = backStack.arguments?.getString("eventId") ?: ""
                            QRScannerScreen(navController, eventId)
                        }
                    }
                }
            }
        }
    }
}

internal fun shouldUseNavigationRail(availableWidth: Dp): Boolean =
    availableWidth >= 600.dp

internal val tabletContentMaxWidth: Dp = 1200.dp

@Composable
private fun BottomNavBar(navController: NavHostController, tabs: List<TabDestination>, todayHome: Boolean) {
    val navBackStackEntry by navController.currentBackStackEntryAsState()
    val currentRoute = navBackStackEntry?.destination?.route

    NavigationBar {
        tabs.forEach { tab ->
            val label = if (tab == TabDestination.Events && todayHome) "Today" else tab.label
            NavigationBarItem(
                selected = currentRoute == tab.route || currentRoute?.startsWith("${tab.route}/") == true,
                onClick = {
                    navController.navigate(tab.route) {
                        popUpTo(navController.graph.findStartDestination().id) { saveState = true }
                        launchSingleTop = true
                        restoreState = true
                    }
                },
                icon = { androidx.compose.material3.Icon(tab.icon, contentDescription = label) },
                label = { Text(label) }
            )
        }
    }
}

@Composable
private fun TabletNavigationRail(navController: NavHostController, tabs: List<TabDestination>, todayHome: Boolean) {
    val navBackStackEntry by navController.currentBackStackEntryAsState()
    val currentRoute = navBackStackEntry?.destination?.route

    NavigationRail {
        tabs.forEach { tab ->
            val label = if (tab == TabDestination.Events && todayHome) "Today" else tab.label
            NavigationRailItem(
                selected = currentRoute == tab.route || currentRoute?.startsWith("${tab.route}/") == true,
                onClick = {
                    navController.navigate(tab.route) {
                        popUpTo(navController.graph.findStartDestination().id) { saveState = true }
                        launchSingleTop = true
                        restoreState = true
                    }
                },
                icon = { androidx.compose.material3.Icon(tab.icon, contentDescription = label) },
                label = { Text(label) },
                alwaysShowLabel = false
            )
        }
    }
}
