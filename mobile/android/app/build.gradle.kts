import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Release signing (upload key). Never committed: read from android/key.properties (git-ignored) or, in CI, from the
// TKT_UPLOAD_* secrets. See docs/mobile/10-native-builds-and-staging.md.
val keyProps = Properties().apply {
    val f = rootProject.file("key.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
fun signingValue(prop: String, env: String): String? = keyProps.getProperty(prop) ?: System.getenv(env)
val uploadStoreFile = signingValue("storeFile", "TKT_UPLOAD_STORE_FILE")
val hasUploadKey = uploadStoreFile != null && file(uploadStoreFile).exists()

android {
    buildFeatures {
        resValues = true // per-flavor app_name
    }

    namespace = "com.tkthouse.app"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.tkthouse.app"
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    // One flavor per environment. Each installs as its own app, so dev/demo/staging/production can sit side by side.
    // The API URL is NOT here: it comes from mobile/config/<flavor>.json (--dart-define-from-file).
    flavorDimensions += "env"
    productFlavors {
        create("dev") {
            dimension = "env"
            applicationIdSuffix = ".dev"
            versionNameSuffix = "-dev"
            resValue("string", "app_name", "TKT House Dev")
            manifestPlaceholders["appScheme"] = "tkthouse-dev"
        }
        create("demo") {
            dimension = "env"
            applicationIdSuffix = ".demo"
            versionNameSuffix = "-demo"
            resValue("string", "app_name", "TKT House Demo")
            manifestPlaceholders["appScheme"] = "tkthouse-demo"
        }
        create("staging") {
            dimension = "env"
            applicationIdSuffix = ".staging"
            versionNameSuffix = "-staging"
            resValue("string", "app_name", "TKT House Staging")
            manifestPlaceholders["appScheme"] = "tkthouse-staging"
        }
        create("prod") {
            dimension = "env"
            resValue("string", "app_name", "TKT House")
            manifestPlaceholders["appScheme"] = "tkthouse"
        }
    }

    signingConfigs {
        if (hasUploadKey) {
            create("upload") {
                storeFile = file(uploadStoreFile!!)
                storePassword = signingValue("storePassword", "TKT_UPLOAD_STORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "TKT_UPLOAD_KEY_ALIAS")
                keyPassword = signingValue("keyPassword", "TKT_UPLOAD_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            // Test builds (dev/demo/staging) without an upload key are signed with the local debug key so they can be
            // installed for QA. Production release builds refuse to build without the upload key (see below).
            signingConfig = if (hasUploadKey) signingConfigs.getByName("upload") else signingConfigs.getByName("debug")
        }
    }
}

gradle.taskGraph.whenReady {
    val prodRelease = allTasks.any { it.project == project && it.name.contains("ProdRelease") && (it.name.startsWith("assemble") || it.name.startsWith("bundle")) }
    if (prodRelease && !hasUploadKey) {
        throw GradleException("Production release builds must be signed with the TKT House upload key: add android/key.properties or the TKT_UPLOAD_* CI secrets.")
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}
