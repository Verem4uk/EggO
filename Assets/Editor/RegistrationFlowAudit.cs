#if UNITY_EDITOR
using System;
using System.Linq;
using System.Reflection;
using UnityEditor;
using UnityEditor.SceneManagement;
using UnityEngine;
using UnityEngine.UI;

public static class RegistrationFlowAudit
{
    public static void Run()
    {
        try
        {
            var scene = EditorSceneManager.OpenScene("Assets/Scenes/MainScene.unity");
            var points = scene.GetRootGameObjects().SelectMany(root => root.GetComponentsInChildren<PointMap>(true)).ToArray();
            var flags = BindingFlags.Instance | BindingFlags.NonPublic;
            var character = scene.GetRootGameObjects()
                .SelectMany(root => root.GetComponentsInChildren<Image>(true))
                .Single(image => image.sprite != null &&
                    AssetDatabase.GetAssetPath(image.sprite) == "Assets/Graphics/EggOCharacter/EggO0.png");
            var accountButton = character.GetComponent<Button>();
            if (accountButton == null || !accountButton.interactable || !character.raycastTarget ||
                accountButton.targetGraphic != character ||
                accountButton.GetComponentInParent<RoadMapScreen>() == null ||
                accountButton.onClick.GetPersistentEventCount() != 1 ||
                accountButton.onClick.GetPersistentTarget(0) is not Controller ||
                accountButton.onClick.GetPersistentMethodName(0) != "OpenAccount")
                throw new InvalidOperationException("Map character must open the account through Controller.OpenAccount.");
            Debug.Log("PASS: existing map character is the account button, with its original sprite and serialized callback.");
            foreach (int level in new[] { 2, 3 })
            {
                var levelPoint = points.Single(point => (int)typeof(PointMap).GetField("ID", flags).GetValue(point) == level);
                var button = (Button)typeof(PointMap).GetField("ActiveEggO", flags).GetValue(levelPoint);
                button.interactable = true;
                levelPoint.Disable();
                if (!button.interactable) throw new InvalidOperationException($"Level {level} disables itself before its modal can be canceled/reopened.");
                var calls = new SerializedObject(button).FindProperty("m_OnClick.m_PersistentCalls.m_Calls");
                bool bound = false;
                for (int i = 0; i < calls.arraySize; i++)
                {
                    var call = calls.GetArrayElementAtIndex(i);
                    if (call.FindPropertyRelative("m_MethodName").stringValue != "PlaySession") continue;
                    bound = call.FindPropertyRelative("m_Target").objectReferenceValue is Controller &&
                        call.FindPropertyRelative("m_Arguments.m_IntArgument").intValue == level;
                }
                if (!bound) throw new InvalidOperationException($"Level {level} scene callback is not bound to Controller.PlaySession({level}).");
                Debug.Log($"PASS: real level {level} button remains clickable after rejected start; serialized Controller callback is intact.");
            }
            // Also compile branches used only by the WebGL player.
            FirebaseAccountCompileCheck.Run();
        }
        catch (Exception error)
        {
            Debug.LogException(error);
            EditorApplication.Exit(1);
        }
    }
}
#endif
