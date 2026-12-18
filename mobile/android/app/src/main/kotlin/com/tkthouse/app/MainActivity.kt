package com.tkthouse.app

import android.app.NotificationChannel
import android.app.NotificationManager
import android.os.Build
import android.os.Bundle
import io.flutter.embedding.android.FlutterActivity

class MainActivity : FlutterActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        createNotificationChannels()
    }

    /**
     * Push channels named after the server's categories (PushMessage.channel), so customers can switch each one off
     * in Android settings. Creating a channel shows nothing and needs no permission.
     */
    private fun createNotificationChannels() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = getSystemService(NotificationManager::class.java) ?: return
        val arabic = resources.configuration.locales[0].language == "ar"
        listOf(
            Triple("transactional", if (arabic) "الطلبات والتذاكر" else "Orders & tickets", NotificationManager.IMPORTANCE_HIGH),
            Triple("reminders", if (arabic) "تذكير بالفعاليات" else "Event reminders", NotificationManager.IMPORTANCE_DEFAULT),
            Triple("marketing", if (arabic) "الأخبار والعروض" else "News & offers", NotificationManager.IMPORTANCE_LOW),
        ).forEach { (id, name, importance) -> manager.createNotificationChannel(NotificationChannel(id, name, importance)) }
    }
}
